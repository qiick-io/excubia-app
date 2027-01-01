import { CollectionCoverage } from '@/components/admin/collection-coverage';
import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link } from '@inertiajs/react';
import {
    CalendarClock,
    ExternalLink,
    PackageSearch,
    Rocket,
    ShieldAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    CursorPageControls,
    type CursorPage,
} from '@/components/admin/cursor-page-controls';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { DataTable } from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageLayout } from '@/components/layout/page-layout';
import { SeverityBadge } from '@/components/reports/severity-badge';
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import fleetRoutes from '@/routes/fleet';
import type { BreadcrumbItem, Severity } from '@/types';
import { CalendarView } from '@/components/fleet/calendar-view';
import type { FleetCalendar } from '@/components/fleet/calendar-view';

import { DismissalText, ProjectLink } from '@/components/fleet/project-details';
import type { Dismissal, ProjectRef } from '@/components/fleet/project-details';
import { ReadinessView } from '@/components/fleet/readiness-view';
import type { Readiness } from '@/components/fleet/readiness-view';

type FleetView = 'readiness' | 'advisories' | 'eol';

type ExposureKind = 'advisory' | 'abandoned' | 'stale';

/** `FleetService::advisoryExposure()` (#20): one package or advisory and its projects. */
type Exposure = {
    key: string;
    kind: ExposureKind;
    ecosystem: 'composer' | 'npm';
    package: string;
    advisoryId: string | null;
    evidenceUrl: string | null;
    replacement: string | null;
    projectCount?: number;
    severity: Severity;
    projects: (ProjectRef & {
        lockedVersion: string;
        fixedVersions: string[];
        severity: Severity;
    })[];
};

/** `FleetService::dismissedAdvisories()` (#148): one dismissed package finding of a project. */
type DismissedExposure = {
    key: string;
    project: ProjectRef;
    kind: ExposureKind;
    ecosystem: 'composer' | 'npm';
    package: string;
    advisoryId: string | null;
    lockedVersion: string;
    severity: Severity;
    dismissal: Dismissal;
};

const VIEWS: FleetView[] = ['readiness', 'advisories', 'eol'];

const VIEW_ICONS: Record<FleetView, LucideIcon> = {
    readiness: Rocket,
    advisories: ShieldAlert,
    eol: CalendarClock,
};

const EXPOSURE_KINDS: ExposureKind[] = ['advisory', 'abandoned', 'stale'];

/**
 * Fleet (`/fleet/{view}`): upgrade readiness (#19), advisory exposure (#20) and the end-of-life
 * calendar (#23) across the projects the user may see: blockers and package risks from the open
 * findings of each (dismissed ones apart, #148), support dates from the latest report.
 */
export default function FleetIndex({
    view,
    readiness = null,
    advisories = null,
    dismissedAdvisories = null,
    search = '',
    calendar = null,
    projectPage,
    advisoryCoverage = null,
}: {
    view: FleetView;
    readiness?: Readiness | null;
    advisories?: Exposure[] | null;
    dismissedAdvisories?: DismissedExposure[] | null;
    search?: string;
    calendar?: FleetCalendar | null;
    projectPage?: CursorPage;
    advisoryCoverage?: { shown: number; total: number } | null;
}) {
    const { t } = useTranslation();
    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            { title: t('fleet.title'), href: fleetRoutes.show.url() },
            {
                title: t(`fleet.views.${view}`),
                href: fleetRoutes.view.url(view),
            },
        ],
        [t, view],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${t('fleet.title')}: ${t(`fleet.views.${view}`)}`} />
            <FleetTabs view={view} />
            {projectPage ? (
                <div className="px-4 pt-2">
                    <CursorPageControls
                        page={projectPage}
                        label={t('dashboard.scope.project')}
                    />
                </div>
            ) : null}
            {view === 'advisories' && advisories !== null ? (
                <AdvisoriesView
                    rows={advisories}
                    dismissedRows={dismissedAdvisories ?? []}
                    serverSearch={search}
                    coverage={advisoryCoverage}
                />
            ) : view === 'eol' && calendar !== null ? (
                <CalendarView calendar={calendar} />
            ) : view === 'readiness' && readiness !== null ? (
                <PageLayout scrollContent>
                    <ReadinessView
                        readiness={readiness}
                        serverSearch={search}
                    />
                </PageLayout>
            ) : null}
        </AppLayout>
    );
}

/**
 * The Fleet tabs (shadcn `Tabs`, `line` variant) as links to their own URLs, as on the project page.
 */
function FleetTabs({ view }: { view: FleetView }) {
    const { t } = useTranslation();

    return (
        <Tabs
            value={view}
            activationMode="manual"
            className="overflow-x-auto border-b px-4"
        >
            <TabsList variant="line" aria-label={t('fleet.views.label')}>
                {VIEWS.map((item) => {
                    const Icon = VIEW_ICONS[item];

                    return (
                        <TabsTrigger
                            key={item}
                            value={item}
                            // Links, no TabsContent: Radix's aria-controls would point at a missing id.
                            aria-controls={undefined}
                            asChild
                        >
                            <Link
                                href={
                                    item === 'readiness'
                                        ? fleetRoutes.show.url()
                                        : fleetRoutes.view.url(item)
                                }
                            >
                                <Icon />
                                {t(`fleet.views.${item}`)}
                            </Link>
                        </TabsTrigger>
                    );
                })}
            </TabsList>
        </Tabs>
    );
}

/** "Dismissed until 2026-12-31: reason", the reason only when given. */
/**
 * Advisory exposure (#20): package or advisory → projects with locked and fixed versions,
 * searchable by package or advisory id on the server and filtered by kind in the browser. The dismissed
 * findings (#148) follow in their own table, with the same filters.
 */
function AdvisoriesView({
    rows,
    dismissedRows,
    serverSearch,
    coverage,
}: {
    rows: Exposure[];
    dismissedRows: DismissedExposure[];
    serverSearch: string;
    coverage: { shown: number; total: number } | null;
}) {
    const { t } = useTranslation();
    const [search, setSearch] = useAdvisorySearch(serverSearch);
    const [kind, setKind] = useState<ExposureKind | ''>('');
    const isMatch = (row: Exposure | DismissedExposure): boolean =>
        kind === '' || row.kind === kind;
    const filtered = rows.filter(isMatch);
    const dismissed = dismissedRows.filter(isMatch);
    const exposureColumns: ColumnDef<(typeof filtered)[number]>[] = [
        {
            id: 'package',
            header: t('fleet.advisories.package'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <div className="font-mono text-xs">{row.package}</div>
                        <div className="text-xs text-muted-foreground">
                            {t(`fleet.advisories.ecosystem.${row.ecosystem}`)}
                        </div>
                    </>
                );
            },
        },
        {
            id: 'advisory',
            header: t('fleet.advisories.advisory'),
            meta: { cellClassName: 'align-top whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <div className="flex flex-wrap items-center gap-1">
                            <Badge variant="outline">
                                {t(`fleet.advisories.kind.${row.kind}`)}
                            </Badge>
                            {row.advisoryId !== null ? (
                                row.evidenceUrl !== null ? (
                                    <a
                                        href={row.evidenceUrl}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="inline-flex items-center gap-0.5 font-mono text-xs text-primary underline underline-offset-4"
                                    >
                                        {row.advisoryId}
                                        <ExternalLink
                                            className="size-3"
                                            aria-hidden
                                        />
                                    </a>
                                ) : (
                                    <span className="font-mono text-xs">
                                        {row.advisoryId}
                                    </span>
                                )
                            ) : null}
                        </div>
                        {row.replacement !== null ? (
                            <p className="mt-1 text-xs text-muted-foreground">
                                {t('fleet.advisories.replacement', {
                                    package: row.replacement,
                                })}
                            </p>
                        ) : null}
                    </>
                );
            },
        },
        {
            id: 'severityLabel',
            header: t('report.severityLabel'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <SeverityBadge severity={row.severity} />
                    </>
                );
            },
        },
        {
            id: 'projects',
            header: t('fleet.advisories.projects'),
            meta: { cellClassName: 'align-top whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <ul className="space-y-1 text-sm">
                            {row.projects.map((project) => (
                                <li
                                    key={project.slug}
                                    className="flex flex-wrap items-center gap-x-2"
                                >
                                    <ProjectLink project={project} />
                                    <span className="font-mono text-xs">
                                        {project.lockedVersion || '—'}
                                        {project.fixedVersions.length > 0
                                            ? ` → ${project.fixedVersions.join(', ')}`
                                            : ''}
                                    </span>
                                    {project.severity !== row.severity ? (
                                        <SeverityBadge
                                            severity={project.severity}
                                        />
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                        {row.projectCount !== undefined ? (
                            <CollectionCoverage
                                shown={row.projects.length}
                                total={row.projectCount}
                            />
                        ) : null}
                    </>
                );
            },
        },
    ];

    const exposure =
        rows.length === 0 ? (
            <PageEmptyState
                icon={PackageSearch}
                title={t('fleet.advisories.emptyTitle')}
                description={t('fleet.advisories.emptyDescription')}
            />
        ) : filtered.length === 0 ? (
            <FilterBarNoResults
                onClearAll={() => {
                    setSearch('');
                    setKind('');
                }}
            />
        ) : (
            <DataTable
                columns={exposureColumns}
                data={filtered}
                getRowId={(row) => String(row.key)}
            />
        );

    const dismissedColumns: ColumnDef<(typeof dismissed)[number]>[] = [
        {
            id: 'package',
            header: t('fleet.advisories.package'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <div className="font-mono text-xs">{row.package}</div>
                        <div className="font-mono text-xs text-muted-foreground">
                            {row.lockedVersion || '—'}
                        </div>
                    </>
                );
            },
        },
        {
            id: 'advisory',
            header: t('fleet.advisories.advisory'),
            meta: { cellClassName: 'align-top whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <div className="flex flex-wrap items-center gap-1">
                            <Badge variant="outline">
                                {t(`fleet.advisories.kind.${row.kind}`)}
                            </Badge>
                            {row.advisoryId !== null ? (
                                <span className="font-mono text-xs">
                                    {row.advisoryId}
                                </span>
                            ) : null}
                        </div>
                    </>
                );
            },
        },
        {
            id: 'severityLabel',
            header: t('report.severityLabel'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <SeverityBadge severity={row.severity} />
                    </>
                );
            },
        },
        {
            id: 'project',
            header: t('fleet.project'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <ProjectLink project={row.project} />
                    </>
                );
            },
        },
        {
            id: 'reason',
            header: t('findings.reason'),
            meta: {
                cellClassName:
                    'align-top text-sm whitespace-normal text-muted-foreground',
            },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <DismissalText dismissal={row.dismissal} />
                    </>
                );
            },
        },
    ];

    return (
        <PageLayout
            // Two tables: the page scrolls instead of the first table.
            scrollContent={dismissed.length > 0}
            filters={
                <AdvisoryFilters
                    search={search}
                    kind={kind}
                    onSearchChange={setSearch}
                    onKindChange={setKind}
                />
            }
        >
            {coverage && coverage.shown < coverage.total ? (
                <p className="text-sm text-muted-foreground">
                    {t('common.showingCount', coverage)}
                </p>
            ) : null}
            {dismissed.length > 0 ? (
                <div className="flex flex-col gap-6">
                    {exposure}
                    <section
                        aria-labelledby="fleet-dismissed-title"
                        className="space-y-3"
                    >
                        <h2
                            id="fleet-dismissed-title"
                            className="text-lg font-medium"
                        >
                            {t('fleet.advisories.dismissedTitle')}
                        </h2>
                        <DataTable
                            columns={dismissedColumns}
                            data={dismissed}
                            getRowId={(row) => String(row.key)}
                        />
                    </section>
                </div>
            ) : (
                exposure
            )}
        </PageLayout>
    );
}

/** Keeps the text search in the URL so it filters the whole portfolio before the cap. */
function useAdvisorySearch(serverSearch: string) {
    const [search, setSearch] = useState(serverSearch);
    const visit = useFilterBarVisit({
        only: [
            'search',
            'advisories',
            'dismissedAdvisories',
            'advisoryCoverage',
            'projectPage',
        ],
    });
    const visitSearch = useCallback(
        (value: string) => visit({ search: value, projects_cursor: null }),
        [visit],
    );
    useDebouncedServerSearch(search.trim(), serverSearch, visitSearch);

    return [search, setSearch] as const;
}

/** The server search and the displayed rows' kind filter. */
function AdvisoryFilters({
    search,
    kind,
    onSearchChange,
    onKindChange,
}: {
    search: string;
    kind: ExposureKind | '';
    onSearchChange: (value: string) => void;
    onKindChange: (value: ExposureKind | '') => void;
}) {
    const { t } = useTranslation();

    return (
        <FilterBar
            search={search}
            onSearchChange={onSearchChange}
            searchPlaceholder={t('fleet.advisories.search')}
            filters={[
                {
                    key: 'kind',
                    label: t('fleet.advisories.kindLabel'),
                    type: 'select',
                    options: EXPOSURE_KINDS.map((item) => ({
                        value: item,
                        label: t(`fleet.advisories.kind.${item}`),
                    })),
                },
            ]}
            values={{ kind: kind === '' ? undefined : kind }}
            onValuesChange={(next) =>
                onKindChange((next.kind as ExposureKind | undefined) ?? '')
            }
        />
    );
}
