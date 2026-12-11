import { Link } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { ArrowUpRight, CalendarClock } from 'lucide-react';
import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { NameSlugCell } from '@/components/admin/name-slug-cell';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import { ProjectAvatar } from '@/components/projects/project-avatar';
import { RuntimeSupportStatusBadge } from '@/components/reports/runtime-support';
import type { SupportStatus } from '@/components/reports/runtime-support';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useDateFormat } from '@/lib/date-format';
import { filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition, FilterOption } from '@/lib/filter-bar';
import { cn } from '@/lib/utils';
import projectsRoutes from '@/routes/projects';
import type { Paginated, RuntimeName } from '@/types';

type CalendarRow = {
    project: {
        slug: string;
        name: string;
        logoUrl: string | null;
        groups: FilterOption[];
    };
    name: RuntimeName;
    version: string | null;
    cycle: string | null;
    activeSupportEndsOn: string | null;
    securitySupportEndsOn: string | null;
    deadline: string;
    status: SupportStatus;
};

/** FleetCalendarService's scoped rows, options and normalized URL filters. */
export type FleetCalendar = {
    rows: Paginated<CalendarRow>;
    hasRows: boolean;
    projects: FilterOption[];
    groups: FilterOption[];
    today: string;
    timelineEndsOn: string;
    filters: {
        search: string;
        project: string[];
        group: string[];
        status: SupportStatus | null;
        deadline: string;
        from: string | null;
        to: string | null;
        sort: 'deadline' | 'name';
        direction: 'asc' | 'desc';
    };
};

const SUPPORT_STATUSES: SupportStatus[] = [
    'supported',
    'ending',
    'ended',
    'unknown',
];
const DEADLINE_PRESETS = [
    'all',
    'overdue',
    'imminent',
    'upcoming',
    'near-or-ended',
    'year',
] as const;
const DEFAULT_DEADLINE = 'all';
const DAY_MS = 86_400_000;

function dayOf(date: string): number {
    return Date.parse(date);
}

/** Keep the same UTC year scale as rows are narrowed or paged. */
function timelineFor({ today, timelineEndsOn }: FleetCalendar) {
    const currentYear = Number(today.slice(0, 4));
    const firstYear = currentYear - 1;
    const lastYear = Math.max(
        currentYear + 1,
        Number(timelineEndsOn.slice(0, 4)),
    );
    const start = Date.UTC(firstYear, 0, 1);
    const end = Date.UTC(lastYear, 11, 31) + DAY_MS;
    const percent = (time: number): number =>
        Math.min(100, Math.max(0, ((time - start) / (end - start)) * 100));

    return {
        years: Array.from(
            { length: lastYear - firstYear + 1 },
            (_, offset) => firstYear + offset,
        ),
        percent,
        today: percent(dayOf(today)),
    };
}

/** The dates and status appear in text columns, so the timeline bars are decorative. */
function SupportTimeline({
    row,
    timeline,
}: {
    row: CalendarRow;
    timeline: ReturnType<typeof timelineFor>;
}) {
    const activeEnd = row.activeSupportEndsOn
        ? timeline.percent(dayOf(row.activeSupportEndsOn))
        : 0;
    const securityEnd = row.securitySupportEndsOn
        ? timeline.percent(dayOf(row.securitySupportEndsOn))
        : 0;

    return (
        <div className="relative h-4 rounded-sm bg-muted" aria-hidden="true">
            {activeEnd > 0 ? (
                <span
                    className="absolute inset-y-0 left-0 rounded-l-sm bg-primary"
                    style={{ width: activeEnd + '%' }}
                />
            ) : null}
            {securityEnd > activeEnd ? (
                <span
                    className="absolute inset-y-0 rounded-r-sm border border-primary bg-primary/30"
                    style={{
                        left: activeEnd + '%',
                        width: securityEnd - activeEnd + '%',
                    }}
                />
            ) : null}
            <span
                className="absolute -inset-y-1 w-0.5 bg-foreground"
                style={{ left: timeline.today + '%' }}
            />
        </div>
    );
}

/** The original active support, security support and today cues above the calendar. */
function CalendarLegend() {
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-muted-foreground">
            <span className="inline-flex items-center gap-1.5">
                <span
                    className="h-2.5 w-4 rounded-sm bg-primary"
                    aria-hidden="true"
                />
                {t('fleet.eol.active')}
            </span>
            <span className="inline-flex items-center gap-1.5">
                <span
                    className="h-2.5 w-4 rounded-sm border border-primary bg-primary/30"
                    aria-hidden="true"
                />
                {t('fleet.eol.security')}
            </span>
            <span className="inline-flex items-center gap-1.5">
                <span className="h-3 w-0.5 bg-foreground" aria-hidden="true" />
                {t('fleet.eol.today')}
            </span>
        </div>
    );
}

/** Fleet end of life uses the same server-driven FilterBar and pinned table as other lists. */
export function CalendarView({ calendar }: { calendar: FleetCalendar }) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const { rows, filters } = calendar;
    const [search, setSearch] = useState(filters.search);
    const visit = useFilterBarVisit({ only: ['calendar'] });
    const applySearch = useCallback(
        (value: string) => visit({ search: value.trim() }),
        [visit],
    );
    useDebouncedServerSearch(search, filters.search, applySearch);

    const definitions: FilterDefinition[] = [
        {
            key: 'project',
            type: 'multiSelect',
            label: t('fleet.project'),
            options: calendar.projects,
        },
        {
            key: 'group',
            type: 'multiSelect',
            label: t('fleet.eol.projectGroup'),
            options: calendar.groups,
        },
        {
            key: 'status',
            type: 'select',
            label: t('fleet.status'),
            options: SUPPORT_STATUSES.map((status) => ({
                value: status,
                label: t('report.support.' + status),
            })),
        },
    ];
    const hasActiveFilters =
        search.trim() !== '' ||
        filters.project.length > 0 ||
        filters.group.length > 0 ||
        filters.status !== null ||
        filters.deadline !== DEFAULT_DEADLINE;
    const clearAll = () => {
        setSearch('');
        visit({
            search: null,
            project: null,
            group: null,
            status: null,
            deadline: null,
            from: null,
            to: null,
        });
    };
    const timeline = timelineFor(calendar);
    const columns: ColumnDef<CalendarRow>[] = [
        {
            id: 'name',
            accessorFn: (row) => row.project.name,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('common.name')}
                />
            ),
            meta: { cellClassName: 'max-w-40', isRowHeader: true },
            cell: ({ row }) => {
                const { project } = row.original;
                const isFirstProjectRow =
                    row.index === 0 ||
                    rows.data[row.index - 1]?.project.slug !== project.slug;

                return isFirstProjectRow ? (
                    <Link
                        href={projectsRoutes.show.url(project.slug)}
                        className="flex min-w-0 items-center gap-2 rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <ProjectAvatar
                            slug={project.slug}
                            name={project.name}
                            logoUrl={project.logoUrl}
                            size="sm"
                        />
                        <NameSlugCell
                            className="text-xs [&_*]:leading-3"
                            name={project.name}
                            slug={project.groups
                                .map((group) => group.label)
                                .join(', ')}
                        />
                    </Link>
                ) : (
                    <span className="sr-only">{project.name}</span>
                );
            },
        },
        {
            id: 'runtime',
            header: t('report.runtime.name'),
            cell: ({ row }) => (
                <>
                    {t('report.runtime.' + row.original.name)}{' '}
                    <span className="font-mono text-xs">
                        {row.original.version ?? row.original.cycle ?? '—'}
                    </span>
                </>
            ),
        },
        {
            id: 'activeUntil',
            header: t('fleet.eol.activeUntil'),
            meta: { cellClassName: 'text-xs tabular-nums' },
            cell: ({ row }) =>
                row.original.activeSupportEndsOn ? (
                    <time dateTime={row.original.activeSupportEndsOn}>
                        {dates.day(row.original.activeSupportEndsOn)}
                    </time>
                ) : (
                    '—'
                ),
        },
        {
            accessorKey: 'deadline',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('fleet.eol.deadline')}
                />
            ),
            cell: ({ row }) => (
                <time
                    dateTime={row.original.deadline}
                    className={cn(
                        'text-xs tabular-nums',
                        row.original.status === 'ended' && 'text-destructive',
                    )}
                >
                    {dates.day(row.original.deadline)}
                </time>
            ),
        },
        {
            id: 'status',
            header: t('fleet.status'),
            cell: ({ row }) => (
                <RuntimeSupportStatusBadge status={row.original.status} />
            ),
        },
        {
            id: 'timeline',
            meta: { headerClassName: 'w-1/2 min-w-80' },
            header: () => (
                <>
                    <div className="relative h-4" aria-hidden="true">
                        {timeline.years.map((year) => (
                            <span
                                key={year}
                                className="absolute text-xs font-normal text-muted-foreground tabular-nums"
                                style={{
                                    left:
                                        timeline.percent(Date.UTC(year, 0, 1)) +
                                        '%',
                                }}
                            >
                                {year}
                            </span>
                        ))}
                    </div>
                    <span className="sr-only">{t('fleet.eol.timeline')}</span>
                </>
            ),
            cell: ({ row }) => (
                <SupportTimeline row={row.original} timeline={timeline} />
            ),
        },
        {
            id: 'actions',
            size: 72,
            header: t('projects.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row }) => (
                <DataTableRowActions label={t('projects.actions')}>
                    <HeaderIconButton
                        asChild
                        size="icon-sm"
                        label={t('fleet.eol.openProject', {
                            name: row.original.project.name,
                        })}
                    >
                        <Link
                            href={projectsRoutes.show.url(
                                row.original.project.slug,
                            )}
                        >
                            <ArrowUpRight aria-hidden="true" />
                        </Link>
                    </HeaderIconButton>
                </DataTableRowActions>
            ),
        },
    ];

    return (
        <PageLayout
            filters={
                <FilterBar
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder={t('fleet.eol.search')}
                    filters={definitions}
                    values={{
                        project: filters.project,
                        group: filters.group,
                        status: filters.status ?? undefined,
                    }}
                    onValuesChange={(values) =>
                        visit(filterValuesToParams(definitions, values))
                    }
                    timeRange={{
                        presets: DEADLINE_PRESETS.map((value) => ({
                            value,
                            label: t('fleet.eol.presets.' + value),
                        })),
                        value: filters.deadline,
                        defaultValue: DEFAULT_DEADLINE,
                        customRange: {
                            from: filters.from ?? '',
                            to: filters.to ?? '',
                        },
                        onPresetChange: (deadline) =>
                            visit({
                                deadline:
                                    deadline === DEFAULT_DEADLINE
                                        ? null
                                        : deadline,
                                from: null,
                                to: null,
                            }),
                        onCustomRangeChange: ({ from, to }) =>
                            visit({
                                deadline: from && to ? 'custom' : null,
                                from,
                                to,
                            }),
                    }}
                    onClearAll={clearAll}
                    isDisabled={!calendar.hasRows}
                />
            }
        >
            {!calendar.hasRows ? (
                <PageEmptyState
                    icon={CalendarClock}
                    title={t('fleet.eol.emptyTitle')}
                    description={t('fleet.eol.emptyDescription')}
                />
            ) : rows.data.length === 0 ? (
                <FilterBarNoResults
                    hasTimeRange
                    onClearAll={hasActiveFilters ? clearAll : undefined}
                />
            ) : (
                <>
                    <CalendarLegend />
                    <DataTable
                        columns={columns}
                        data={rows.data}
                        getRowId={(row) => row.project.slug + ':' + row.name}
                        pagination={rows}
                        sort={{
                            id: filters.sort,
                            direction: filters.direction,
                        }}
                        onSortChange={({ id, direction }) =>
                            visit({
                                sort: id === 'deadline' ? null : id,
                                direction:
                                    direction === 'asc' ? null : direction,
                            })
                        }
                        columnPinning={{ left: ['name'], right: ['actions'] }}
                    />
                </>
            )}
        </PageLayout>
    );
}
