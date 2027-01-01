import type { ColumnDef } from '@tanstack/react-table';
import { Link, usePage } from '@inertiajs/react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { KpiTile } from '@/components/charts/kpi-tile';
import { KpiRatio } from '@/components/dashboard/kpi-history';
import { InfoHint } from '@/components/info-hint';
import { TableCellDetails } from '@/components/table-cell-details';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import fleetRoutes from '@/routes/fleet';
import projectsRoutes from '@/routes/projects';
import { useDateFormat } from '@/lib/date-format';
import { formatNumber } from '@/lib/format';
import { Rocket } from 'lucide-react';
import { useState } from 'react';
import { dismissalText, ProjectLink } from '@/components/fleet/project-details';
import type { Dismissal, ProjectRef } from '@/components/fleet/project-details';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { getQueryParam } from '@/lib/admin-query-params';

const READINESS_ID = 'fleet-readiness';

type Blocker = {
    package: string;
    lockedVersion: string;
    isPreReleaseOnly: boolean;
};

/** `FleetService::upgradeReadiness()` (#19). */
export type Readiness = {
    targets: { targetMajor: number; ready: number; total: number }[];
    unknown: number;
    projects: {
        project: ProjectRef;
        laravelVersion: string | null;
        targetMajor: number | null;
        status: 'ready' | 'blocked' | 'unknown';
        blockers: Blocker[];
        blockerCount: number;
        dismissedBlockerCount: number;
        dismissedBlockers: (Blocker & { dismissal: Dismissal })[];
        uncheckedPackages: number;
        hasReport: boolean;
        planSteps: number;
    }[];
};

const READINESS_VARIANTS = {
    ready: 'success',
    blocked: 'warning',
    unknown: 'muted',
} as const;

/**
 * One blocking package in the details popover (#290): its name, the locked version and, when
 * only a pre-release allows the next major, that note. The popover items are plain text.
 */
function blockerLabel(t: TFunction, blocker: Blocker): string {
    const label = [blocker.package, blocker.lockedVersion]
        .filter((part) => part !== '')
        .join(' ');

    return blocker.isPreReleaseOnly
        ? `${label} · ${t('fleet.readiness.preReleaseOnly')}`
        : label;
}

/**
 * Upgrade readiness (#19): per next Laravel major, how many projects can move today, then each
 * project with the packages that block it and a link to its upgrade plan.
 */
export function ReadinessView({ readiness }: { readiness: Readiness }) {
    const { t, i18n } = useTranslation();
    const dates = useDateFormat();
    const visit = useFilterBarVisit();
    const { url } = usePage();
    const [search, setSearch] = useState('');
    const queryStatus = getQueryParam(url, 'status');
    const status =
        queryStatus === 'ready' ||
        queryStatus === 'blocked' ||
        queryStatus === 'unknown'
            ? queryStatus
            : undefined;
    const hasPlan = getQueryParam(url, 'plan') === '1';

    const drilldown = (query: Record<string, string>) =>
        fleetRoutes.show.url({ query }) + `#${READINESS_ID}`;
    const clearFilters = () => {
        setSearch('');
        visit({ status: null, plan: null });
    };

    if (readiness.projects.length === 0) {
        return (
            <PageEmptyState
                icon={Rocket}
                title={t('fleet.empty.title')}
                description={t('fleet.empty.description')}
            />
        );
    }

    const locale = i18n.language;
    const readyCount = readiness.targets.reduce(
        (sum, target) => sum + target.ready,
        0,
    );
    const targetTotal = readiness.targets.reduce(
        (sum, target) => sum + target.total,
        0,
    );
    const blockedCount = readiness.projects.filter(
        (row) => row.status === 'blocked',
    ).length;
    // How many blocked projects each package holds back, so the tile names the worst one. Only
    // blocked rows count: a row the check skipped may still carry an older blocker.
    const projectsPerBlocker = new Map<string, number>();

    for (const row of readiness.projects.filter(
        (project) => project.status === 'blocked',
    )) {
        for (const blocker of row.blockers) {
            projectsPerBlocker.set(
                blocker.package,
                (projectsPerBlocker.get(blocker.package) ?? 0) + 1,
            );
        }
    }

    const worstBlocker = [...projectsPerBlocker].sort(
        (first, second) => second[1] - first[1],
    )[0];
    const projectsWithPlan = readiness.projects.filter(
        (row) => row.hasReport && row.planSteps > 0,
    );
    const searchTerm = search.trim().toLowerCase();
    const filteredProjects = (
        hasPlan ? projectsWithPlan : readiness.projects
    ).filter(
        (row) =>
            (status === undefined || row.status === status) &&
            `${row.project.name} ${row.project.slug}`
                .toLowerCase()
                .includes(searchTerm),
    );
    const planStepTotal = projectsWithPlan.reduce(
        (sum, row) => sum + row.planSteps,
        0,
    );

    return (
        // When the KPI tiles stack, let the card grow with the rows and let PageLayout scroll.
        <div className="flex flex-col gap-4 xl:grow">
            {/* The key numbers row of app-ui docs/charts.md: always four tiles, so no holes. */}
            <section
                aria-label={t('charts.keyMetrics')}
                className="grid shrink-0 grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4"
            >
                <KpiTile
                    label={t('fleet.readiness.kpi.ready')}
                    href={drilldown({ status: 'ready' })}
                    value={<KpiRatio value={readyCount} total={targetTotal} />}
                    secondary={[
                        ...readiness.targets.map((target) =>
                            t('fleet.readiness.kpi.target', {
                                major: target.targetMajor,
                                ready: target.ready,
                                total: target.total,
                            }),
                        ),
                        readiness.unknown > 0
                            ? t('fleet.readiness.kpi.unknown', {
                                  count: readiness.unknown,
                              })
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                />
                <KpiTile
                    label={t('fleet.readiness.kpi.blocked')}
                    href={drilldown({ status: 'blocked' })}
                    value={
                        <KpiRatio
                            value={blockedCount}
                            total={readiness.projects.length}
                        />
                    }
                />
                <KpiTile
                    label={t('fleet.readiness.blockers')}
                    value={formatNumber(
                        projectsPerBlocker.size,
                        undefined,
                        locale,
                    )}
                    secondary={
                        worstBlocker
                            ? t('fleet.readiness.kpi.worstBlocker', {
                                  package: worstBlocker[0],
                                  count: worstBlocker[1],
                              })
                            : undefined
                    }
                />
                <KpiTile
                    label={t('fleet.readiness.kpi.plans')}
                    href={drilldown({ plan: '1' })}
                    value={
                        <KpiRatio
                            value={projectsWithPlan.length}
                            total={readiness.projects.length}
                        />
                    }
                    secondary={
                        planStepTotal > 0
                            ? t('fleet.readiness.kpi.steps', {
                                  count: planStepTotal,
                              })
                            : undefined
                    }
                />
            </section>
            <Card id={READINESS_ID} className="scroll-mt-4 gap-4 py-4 xl:grow">
                <CardHeader className="shrink-0 pb-0">
                    <CardTitle className="flex items-center gap-1">
                        {t('fleet.readiness.projectsTitle')}
                        <InfoHint
                            label={t('common.aboutTopic', {
                                topic: t('fleet.readiness.projectsTitle'),
                            })}
                        >
                            {t('fleet.readiness.description')}
                        </InfoHint>
                    </CardTitle>
                </CardHeader>
                <CardContent className="flex flex-col gap-3 xl:grow">
                    <div className="shrink-0">
                        <FilterBar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t('projects.searchPlaceholder')}
                            filters={[
                                {
                                    key: 'status',
                                    type: 'select',
                                    label: t('fleet.status'),
                                    options: [
                                        {
                                            value: 'ready',
                                            label: t(
                                                'fleet.readiness.kpi.ready',
                                            ),
                                        },
                                        {
                                            value: 'blocked',
                                            label: t(
                                                'fleet.readiness.kpi.blocked',
                                            ),
                                        },
                                        {
                                            value: 'unknown',
                                            label: t(
                                                'fleet.readiness.status.unknown',
                                            ),
                                        },
                                    ],
                                },
                                {
                                    key: 'plan',
                                    type: 'boolean',
                                    label: t('fleet.readiness.kpi.plans'),
                                },
                            ]}
                            values={{ status, plan: hasPlan }}
                            onValuesChange={(values) =>
                                visit({
                                    status:
                                        typeof values.status === 'string'
                                            ? values.status
                                            : null,
                                    plan: values.plan === true ? '1' : null,
                                })
                            }
                            onClearAll={clearFilters}
                        />
                    </div>
                    {filteredProjects.length === 0 ? (
                        <FilterBarNoResults onClearAll={clearFilters} />
                    ) : (
                        <DataTable
                            // On desktop, size containment lets the panel fill the card. The
                            // minimum leaves room for the sticky header, a row and scrollbar.
                            className="flex-none xl:min-h-28 xl:flex-1 xl:[contain:size] [&_thead]:bg-card!"
                            columns={readinessColumns(t, dates.day)}
                            data={filteredProjects}
                            getRowId={(row) => String(row.project.slug)}
                        />
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

function readinessColumns(
    t: TFunction,
    formatDay: (day: string) => string,
): ColumnDef<Readiness['projects'][number]>[] {
    return [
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
            id: 'laravel',
            header: t('report.runtime.laravel'),
            meta: { cellClassName: 'align-top font-mono text-xs' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return <>{row.laravelVersion ?? '—'}</>;
            },
        },
        {
            id: 'status',
            header: t('fleet.status'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <Badge variant={READINESS_VARIANTS[row.status]}>
                            {row.status === 'unknown' ||
                            row.targetMajor === null
                                ? t('fleet.readiness.status.unknown')
                                : t(`fleet.readiness.status.${row.status}`, {
                                      major: row.targetMajor,
                                  })}
                        </Badge>
                    </>
                );
            },
        },
        {
            id: 'blockers',
            header: t('fleet.readiness.blockers'),
            meta: { cellClassName: 'align-top max-w-0 min-w-56' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        {row.blockers.length === 0 ? (
                            <span className="text-sm text-muted-foreground">
                                {row.hasReport ? '—' : t('dashboard.noReports')}
                            </span>
                        ) : (
                            <TableCellDetails
                                summary={t('fleet.readiness.blockersSummary', {
                                    count: row.blockers.length,
                                    first: row.blockers[0].package,
                                    others: row.blockers.length - 1,
                                })}
                                title={t('fleet.readiness.blockers')}
                                triggerLabel={t(
                                    'fleet.readiness.showBlockers',
                                    {
                                        count: row.blockers.length,
                                    },
                                )}
                                items={row.blockers.map((blocker) => ({
                                    id: blocker.package,
                                    label: blockerLabel(t, blocker),
                                }))}
                            />
                        )}
                        {row.blockerCount > row.blockers.length ? (
                            <span className="text-xs text-muted-foreground">
                                {t('common.showingCount', {
                                    shown: row.blockers.length,
                                    total: row.blockerCount,
                                })}
                            </span>
                        ) : null}
                        {row.dismissedBlockers.length > 0 ||
                        row.uncheckedPackages > 0 ? (
                            <div className="flex min-w-0 items-center gap-2 text-xs text-muted-foreground">
                                {row.dismissedBlockers.length > 0 ? (
                                    <TableCellDetails
                                        summary={t(
                                            'fleet.readiness.dismissedBlockers',
                                            {
                                                count: row.dismissedBlockers
                                                    .length,
                                            },
                                        )}
                                        title={t(
                                            'fleet.readiness.dismissedBlockersTitle',
                                        )}
                                        triggerLabel={t(
                                            'fleet.readiness.showDismissedBlockers',
                                            {
                                                count: row.dismissedBlockers
                                                    .length,
                                            },
                                        )}
                                        items={row.dismissedBlockers.map(
                                            (blocker) => ({
                                                id: blocker.package,
                                                label: `${blocker.package} · ${dismissalText(t, formatDay, blocker.dismissal)}`,
                                            }),
                                        )}
                                    />
                                ) : null}
                                {row.uncheckedPackages > 0 ? (
                                    <span className="truncate">
                                        {t(
                                            'fleet.readiness.uncheckedPackages',
                                            {
                                                count: row.uncheckedPackages,
                                            },
                                        )}
                                    </span>
                                ) : null}
                            </div>
                        ) : null}
                    </>
                );
            },
        },
        {
            id: 'upgradePlan',
            header: t('report.upgradePlan'),
            meta: { cellClassName: 'align-top' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        {row.hasReport ? (
                            <Link
                                href={projectsRoutes.view.url({
                                    project: row.project.slug,
                                    view: 'plan',
                                })}
                                className="text-sm text-primary underline underline-offset-4"
                            >
                                {t('fleet.readiness.planLink', {
                                    count: row.planSteps,
                                })}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </>
                );
            },
        },
    ];
}
