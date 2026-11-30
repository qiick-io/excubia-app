import { useNumberFormat } from '@/hooks/use-number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { router } from '@inertiajs/react';
import {
    Bug,
    CheckCheck,
    EyeOff,
    RotateCcw,
    SearchX,
    Sparkles,
    UserCheck,
} from 'lucide-react';
import type { RowSelectionState } from '@tanstack/react-table';
import { useCallback, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    DataTableRowActions,
    dataTableSelectColumn,
    type DataTableSort,
} from '@/components/admin/data-table';
import { FilterBar } from '@/components/admin/filter-bar';
import { TimeRangeMenu } from '@/components/admin/filter-bar-fields';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { EmptyStatus } from '@/components/empty-status';
import type { FilterBarView } from '@/components/admin/filter-bar';
import { PageLayout } from '@/components/layout/page-layout';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useListShortcuts } from '@/hooks/use-list-shortcuts';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { filterValuesToParams } from '@/lib/filter-bar';
import { useExceptionFilters } from '@/components/reports/exception-filters';
import type { ExceptionInboxFilters } from '@/components/reports/exception-filters';
import { savedViewHref } from '@/lib/inbox-views';
import {
    AssigneeRowActions,
    AssigneeSelect,
    assigneeColumn,
    saveAssignee,
    useCurrentUserId,
    type AssigneeOption,
} from '@/components/reports/assignee-select';
import { useCopyWithToast } from '@/components/reports/fix-actions';
import { ReleaseLabel, shortRelease } from '@/components/reports/release-label';
import { StackedBarChart } from '@/components/reports/severity-chart';
import type { ChartZoomHandler } from '@/components/reports/severity-chart';
import {
    useRangeTexts,
    useZoomToRange,
    deployMarkers,
    useFilterBarTimeRange,
} from '@/components/reports/time-range-picker';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { cn } from '@/lib/utils';
import projectsRoutes from '@/routes/projects';
import type { ExceptionGroupRow, RuntimeDeploy, TimeRange } from '@/types';
import type { Paginated } from '@/types/admin';
import { useDateFormat } from '@/lib/date-format';
import { DrawerCloseButton } from '@/components/drawer-close-button';

const EXCEPTIONS_GUIDE_URL =
    'https://github.com/qiick-io/excubia-core/blob/main/docs/guides/exception-capture.md';

export type ExceptionInbox = {
    groups: Paginated<ExceptionGroupRow>;
    filters: ExceptionInboxFilters & {
        search: string;
        direction: DataTableSort['direction'] | null;
    };
    counts: { all: number; open: number; mine: number; new: number };
    /** Every environment the project reported, the environment filter's options. */
    environments: string[];
};

const STATUS_VARIANTS = {
    open: 'destructive',
    resolved: 'success',
    ignored: 'muted',
} as const;

/**
 * Exceptions of a project grouped into issues (#26), as an admin list (app-ui
 * `docs/list-page.md`): the saved views, then the filter bar with the search, the Filters menu
 * (status, Open by default; assignee; environment; where; assigned to me; new in 24 hours) and
 * the one time range dropdown (#113), the active filters as chips under it. The table pins the exception column (and select) left and actions right. A
 * detail drawer shows the assignee (#254), occurrences over the range, the stack and the actions
 * (resolve, ignore, reopen, copy a fix prompt). Filters are server-driven (#564 family); each row
 * can be assigned from its actions (#332).
 */
export function ExceptionsView({
    projectId,
    slug,
    inbox,
    linkedException,
    hasExceptions,
    range,
    deploys,
    canManage,
    assignees = [],
}: {
    projectId: number;
    slug: string;
    inbox: ExceptionInbox;
    linkedException: ExceptionGroupRow | null;
    /** Whether the project has groups at all, also outside the range. */
    hasExceptions: boolean;
    range: TimeRange;
    deploys: RuntimeDeploy[];
    canManage: boolean;
    /** Who a group may be assigned to (#254). */
    assignees?: AssigneeOption[];
}) {
    const { t } = useTranslation();
    const formatNumber = useNumberFormat();
    const dates = useDateFormat();
    const rangeTexts = useRangeTexts(range);
    const zoom = useZoomToRange(slug, 'exceptions');
    const { filters, counts } = inbox;
    const groups = inbox.groups.data;
    const { status, isMine, isNewOnly } = filters;
    // Filters no saved view sets: while any is on, no view is the active one.
    const hasNarrowingFilters =
        filters.assignees.length > 0 ||
        filters.environments.length > 0 ||
        filters.where.length > 0;
    const [search, setSearch] = useState(filters.search);
    const currentUserId = useCurrentUserId();
    const sort: DataTableSort | undefined =
        filters.direction === null
            ? undefined
            : { id: 'assignee', direction: filters.direction };
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const selected =
        groups.find((group) => group.id === selectedId) ??
        (linkedException?.id === selectedId ? linkedException : null);
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({});
    const selectedIds = Object.keys(rowSelection)
        .filter((id) => rowSelection[id])
        .map(Number);
    // `?exception=<id>` opens a group's drawer, so the palette and links can point at one.
    const deepLink = useDrawerDeepLink({
        editParam: 'exception',
        onEdit: (id) => setSelectedId(Number(id)),
    });

    const visitFilters = useFilterBarVisit({
        only: ['exceptionInbox', 'linkedException'],
        onSuccess: () => setRowSelection({}),
    });
    const exceptionFilters = useExceptionFilters({
        filters,
        assignees,
        rowAssignees: groups.map((group) => group.assignee),
        environments: inbox.environments,
    });
    const timeRange = useFilterBarTimeRange(slug, 'exceptions', range);
    const visitSearch = useCallback(
        (value: string) => visitFilters({ search: value }),
        [visitFilters],
    );
    useDebouncedServerSearch(search.trim(), filters.search, visitSearch);

    // Keyboard triage (#277): j / k, Enter, x, e resolve, a assign to me.
    const listShortcuts = useListShortcuts({
        rows: groups,
        getRowId: (group) => String(group.id),
        isEnabled: selected === null,
        onOpen: (group) => {
            setSelectedId(group.id);
            deepLink.syncEdit(group.id);
        },
        onToggleSelect: canManage
            ? (group) =>
                  setRowSelection((current) => ({
                      ...current,
                      [String(group.id)]: !current[String(group.id)],
                  }))
            : undefined,
        primaryAction: {
            keys: 'e',
            description: t('exceptions.resolve'),
            isEnabled: canManage,
            handler: (group) =>
                router.patch(
                    projectsRoutes.exceptions.update.url({
                        project: projectId,
                        exceptionGroup: group.id,
                    }),
                    { status: 'resolved' },
                    { preserveScroll: true, preserveState: true },
                ),
        },
        secondaryAction: {
            keys: 'a',
            description: t('exceptions.assignToMe'),
            isEnabled:
                canManage &&
                currentUserId !== null &&
                assignees.some((option) => option.id === currentUserId),
            handler: (group) =>
                saveAssignee(
                    projectsRoutes.exceptions.assignee.url({
                        project: projectId,
                        exceptionGroup: group.id,
                    }),
                    currentUserId,
                ),
        },
    });

    if (counts.all === 0 && selected === null) {
        return (
            <PageLayout
                filtersRight={
                    hasExceptions ? (
                        <TimeRangeMenu timeRange={timeRange} />
                    ) : undefined
                }
            >
                {hasExceptions ? (
                    <PageEmptyState
                        icon={SearchX}
                        title={t('exceptions.emptyRangeTitle')}
                        description={t('exceptions.emptyRangeDescription', {
                            during: rangeTexts.during,
                        })}
                    />
                ) : (
                    <PageEmptyState
                        icon={Bug}
                        title={t('exceptions.emptyTitle')}
                        description={t('exceptions.emptyDescription')}
                        docsHref={EXCEPTIONS_GUIDE_URL}
                        docsLabel={t('exceptions.guide')}
                    />
                )}
            </PageLayout>
        );
    }

    const hasActiveFilters =
        search.trim() !== '' ||
        status !== 'open' ||
        isMine ||
        isNewOnly ||
        hasNarrowingFilters;

    const savedViews: FilterBarView[] = [
        {
            id: 'unresolved',
            label: t('exceptions.views.unresolved'),
            href: savedViewHref({}),
            count: counts.open,
        },
        {
            id: 'mine',
            label: t('exceptions.views.mine'),
            href: savedViewHref({ assigned: 'me' }),
            count: counts.mine,
        },
        {
            id: 'new',
            label: t('exceptions.views.new'),
            href: savedViewHref({ new: '24h' }),
            count: counts.new,
        },
    ];
    const activeSavedViewId =
        status !== 'open' || search.trim() !== '' || hasNarrowingFilters
            ? undefined
            : isMine && !isNewOnly
              ? 'mine'
              : isNewOnly && !isMine
                ? 'new'
                : !isMine && !isNewOnly
                  ? 'unresolved'
                  : undefined;

    const changeStatus = (nextStatus: ExceptionGroupRow['status']): void => {
        router.patch(
            projectsRoutes.exceptions.bulk.status.url(projectId),
            { ids: selectedIds, status: nextStatus },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setRowSelection({}),
            },
        );
    };
    const assignSelection = (assigneeId: number | null): void => {
        router.put(
            projectsRoutes.exceptions.bulk.assignee.url(projectId),
            { ids: selectedIds, assigned_user_id: assigneeId },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setRowSelection({}),
            },
        );
    };
    const bulkActions = (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => changeStatus('resolved')}
                data-test="bulk-resolved"
            >
                <CheckCheck className="size-4" aria-hidden="true" />
                {t('exceptions.resolve')}
            </Button>
            <Button
                type="button"
                variant="outline"
                onClick={() => changeStatus('ignored')}
                data-test="bulk-ignored"
            >
                <EyeOff className="size-4" aria-hidden="true" />
                {t('exceptions.ignore')}
            </Button>
            <Button
                type="button"
                variant="outline"
                onClick={() => changeStatus('open')}
                data-test="bulk-open"
            >
                <RotateCcw className="size-4" aria-hidden="true" />
                {t('exceptions.reopen')}
            </Button>
            {currentUserId !== null &&
            assignees.some((option) => option.id === currentUserId) ? (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => assignSelection(currentUserId)}
                >
                    <UserCheck className="size-4" aria-hidden="true" />
                    {t('exceptions.assignToMe')}
                </Button>
            ) : null}
        </>
    );

    const exceptionColumns: ColumnDef<ExceptionGroupRow>[] = [
        ...(canManage
            ? [
                  dataTableSelectColumn<ExceptionGroupRow>({
                      selectAllLabel: t('exceptions.selectAll'),
                      getRowLabel: (group) =>
                          t('exceptions.selectRow', { name: group.class }),
                  }),
              ]
            : []),
        {
            id: 'exception',
            header: t('exceptions.exception'),
            meta: { cellClassName: 'max-w-[32rem]' },
            cell: ({ row }) => {
                const group = row.original;

                return (
                    // Capped so the whole table, the pinned actions included, fits at 1440px.
                    <div className="max-w-64">
                        <div className="truncate font-mono text-xs font-medium">
                            {group.class}
                        </div>
                        <div className="truncate text-sm text-muted-foreground">
                            {group.message}
                        </div>
                    </div>
                );
            },
        },
        {
            id: 'context',
            header: t('exceptions.context'),
            meta: { cellClassName: 'max-w-[14rem]' },
            cell: ({ row }) => {
                const group = row.original;

                return (
                    <>
                        <div className="max-w-40 truncate text-sm">
                            {group.context.name}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {t(`exceptions.kind.${group.context.kind}`)}
                        </div>
                    </>
                );
            },
        },
        {
            id: 'environment',
            header: t('exceptions.environment'),
            cell: ({ row }) => {
                const group = row.original;

                return (
                    <>
                        <Badge variant="outline">{group.environment}</Badge>
                    </>
                );
            },
        },
        {
            id: 'inRange',
            header: t('exceptions.inRange'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right tabular-nums',
            },
            cell: ({ row }) => {
                const group = row.original;

                return <>{formatNumber(group.range_count ?? 0)}</>;
            },
        },
        {
            id: 'count',
            header: t('exceptions.count'),
            meta: {
                headerClassName: 'text-right',
                cellClassName: 'text-right tabular-nums',
            },
            cell: ({ row }) => {
                const group = row.original;

                return <>{formatNumber(group.count)}</>;
            },
        },
        assigneeColumn<ExceptionGroupRow>(
            t('assignee.column'),
            (group) => group.assignee,
        ),
        {
            id: 'lastSeen',
            header: t('exceptions.lastSeen'),
            meta: {
                headerClassName: 'text-right',
                cellClassName:
                    'text-right text-xs text-muted-foreground tabular-nums',
            },
            cell: ({ row }) => {
                const group = row.original;

                return <>{dates.dateTime(group.last_seen_at)}</>;
            },
        },
        {
            id: 'statusLabel',
            header: t('exceptions.statusLabel'),
            cell: ({ row }) => {
                const group = row.original;

                return (
                    <>
                        <div className="flex flex-wrap gap-1">
                            <Badge variant={STATUS_VARIANTS[group.status]}>
                                {t(`exceptions.status.${group.status}`)}
                            </Badge>
                            {group.regressed_release !== null ? (
                                <Badge
                                    variant="warning"
                                    title={group.regressed_release}
                                >
                                    {t('exceptions.regressedIn', {
                                        release: shortRelease(
                                            group.regressed_release,
                                        ),
                                    })}
                                </Badge>
                            ) : null}
                        </div>
                    </>
                );
            },
        },
        ...(canManage
            ? [
                  {
                      size: 72,
                      id: 'actions',
                      header: t('exceptions.actions'),
                      meta: {
                          headerClassName: 'w-[1%] text-right',
                          cellClassName: 'text-right',
                          isRowClickIgnored: true,
                      },
                      cell: ({ row }) => (
                          <DataTableRowActions label={t('exceptions.actions')}>
                              <AssigneeRowActions
                                  url={projectsRoutes.exceptions.assignee.url({
                                      project: projectId,
                                      exceptionGroup: row.original.id,
                                  })}
                                  itemLabel={row.original.class}
                                  assignee={row.original.assignee}
                                  options={assignees}
                              />
                          </DataTableRowActions>
                      ),
                  } satisfies ColumnDef<ExceptionGroupRow>,
              ]
            : []),
    ];

    return (
        <Drawer
            direction="right"
            autoFocus
            open={selected !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setSelectedId(null);
                    deepLink.syncClosed();
                }
            }}
        >
            <PageLayout
                filters={
                    <FilterBar
                        views={savedViews}
                        activeViewId={activeSavedViewId}
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('exceptions.search')}
                        filters={exceptionFilters.definitions}
                        values={exceptionFilters.values}
                        onValuesChange={(values) =>
                            visitFilters(
                                filterValuesToParams(
                                    exceptionFilters.definitions,
                                    values,
                                ),
                            )
                        }
                        timeRange={timeRange}
                        selectedCount={selectedIds.length}
                        onClearAll={() => {
                            // One full visit to the unfiltered list (the time range is a page
                            // prop, not part of the partial reload); only the sort survives.
                            const current = new URLSearchParams(
                                window.location.search,
                            );
                            const kept = ['sort', 'direction'].flatMap(
                                (key) => {
                                    const value = current.get(key);

                                    return value === null ? [] : [[key, value]];
                                },
                            );

                            router.get(
                                projectsRoutes.view.url(
                                    { project: slug, view: 'exceptions' },
                                    { query: Object.fromEntries(kept) },
                                ),
                                {},
                                {
                                    preserveScroll: true,
                                    preserveState: true,
                                    replace: true,
                                    // After the visit, so the debounced search sends no second one.
                                    onSuccess: () => {
                                        setSearch('');
                                        setRowSelection({});
                                    },
                                },
                            );
                        }}
                        onClearSelection={() => setRowSelection({})}
                        bulkActions={bulkActions}
                    />
                }
            >
                {inbox.groups.total === 0 ? (
                    <PageEmptyState
                        icon={SearchX}
                        title={
                            <EmptyStatus>
                                {t('exceptions.noMatchTitle')}
                            </EmptyStatus>
                        }
                        description={t('exceptions.noMatchDescription')}
                        action={
                            hasActiveFilters ? (
                                <Button
                                    type="button"
                                    onClick={() => {
                                        setSearch('');
                                        visitFilters({
                                            search: null,
                                            assigned: null,
                                            assignee: null,
                                            new: null,
                                            environment: null,
                                            where: null,
                                            status: 'all',
                                        });
                                    }}
                                >
                                    {t('common.clearFilters')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <DataTable
                        columns={exceptionColumns}
                        data={groups}
                        pagination={inbox.groups}
                        getRowId={(group) => String(group.id)}
                        sort={sort}
                        onSortChange={(nextSort) =>
                            visitFilters({
                                sort: nextSort.id,
                                direction: nextSort.direction,
                            })
                        }
                        rowSelection={canManage ? rowSelection : undefined}
                        onRowSelectionChange={setRowSelection}
                        columnPinning={{
                            left: canManage
                                ? ['select', 'exception']
                                : ['exception'],
                            right: canManage ? ['actions'] : [],
                        }}
                        onRowClick={(group) => {
                            setSelectedId(group.id);
                            deepLink.syncEdit(group.id);
                        }}
                        getRowProps={(group) => {
                            const activeRowProps =
                                listShortcuts.getActiveRowProps(group);

                            return {
                                ...activeRowProps,
                                className: cn(
                                    'cursor-pointer',
                                    activeRowProps.className,
                                ),
                            };
                        }}
                    />
                )}
            </PageLayout>

            {selected ? (
                <ExceptionDrawer
                    projectId={projectId}
                    group={selected}
                    range={range}
                    deploys={deploys}
                    canManage={canManage}
                    assignees={assignees}
                    onZoom={zoom}
                />
            ) : null}
        </Drawer>
    );
}

/**
 * One exception group: masked message, occurrences over the range with the deploy markers,
 * chain, stack (project frames emphasised), timing, and the actions.
 */
function ExceptionDrawer({
    projectId,
    group,
    range,
    deploys,
    canManage,
    assignees,
    onZoom,
}: {
    projectId: number;
    group: ExceptionGroupRow;
    range: TimeRange;
    deploys: RuntimeDeploy[];
    canManage: boolean;
    assignees: AssigneeOption[];
    onZoom: ChartZoomHandler;
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const rangeTexts = useRangeTexts(range);
    const phrases = { bucket: rangeTexts.bucket, during: rangeTexts.during };
    const copyWithToast = useCopyWithToast();
    const titleRef = useRef<HTMLHeadingElement>(null);

    const focusOnOpen = (event: Event): void => {
        // The title is present regardless of the user's permissions or viewport.
        titleRef.current?.focus({ preventScroll: true });

        if (document.activeElement === titleRef.current) {
            event.preventDefault();
        }
    };

    const setStatus = (status: ExceptionGroupRow['status']): void => {
        router.patch(
            projectsRoutes.exceptions.update.url({
                project: projectId,
                exceptionGroup: group.id,
            }),
            { status },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <DrawerContent
            className="data-[vaul-drawer-direction=right]:max-w-2xl"
            onOpenAutoFocus={focusOnOpen}
        >
            <DrawerHeader className="pr-14">
                <DrawerTitle
                    ref={titleRef}
                    tabIndex={-1}
                    className="font-mono text-sm break-all"
                >
                    {group.class}
                </DrawerTitle>
                <DrawerDescription>
                    {t('exceptions.summary', {
                        count: group.count,
                        environment: group.environment,
                        first: dates.dateTime(group.first_seen_at),
                        last: dates.dateTime(group.last_seen_at),
                    })}
                </DrawerDescription>
            </DrawerHeader>
            <DrawerBody className="gap-4">
                <AssigneeSelect
                    id={`exception-assignee-${group.id}`}
                    url={projectsRoutes.exceptions.assignee.url({
                        project: projectId,
                        exceptionGroup: group.id,
                    })}
                    assignee={group.assignee}
                    options={assignees}
                    canAssign={canManage}
                />
                <section className="flex flex-col gap-1">
                    <h3 className="text-sm font-medium">
                        {t('exceptions.occurrences')}
                    </h3>
                    <p className="text-xs text-muted-foreground">
                        {t('exceptions.occurrencesDescription', phrases)}
                    </p>
                    <div className="h-40">
                        <StackedBarChart
                            data={(group.timeline ?? []).map((point) => ({
                                label: point.at,
                                count: point.count,
                            }))}
                            formatLabel={rangeTexts.bucketText}
                            onZoom={onZoom}
                            markers={deployMarkers(
                                deploys,
                                t('runtime.deploy'),
                            )}
                            series={[
                                {
                                    key: 'count',
                                    label: t('exceptions.occurrences'),
                                    color: 'var(--runtime-chart-error)',
                                },
                            ]}
                            label={t('exceptions.occurrencesChartLabel', {
                                count: group.range_count ?? 0,
                                ...phrases,
                            })}
                        />
                    </div>
                </section>
                <section className="flex flex-col gap-1">
                    <h3 className="text-sm font-medium">
                        {t('exceptions.message')}
                    </h3>
                    <p className="rounded-md bg-muted p-3 font-mono text-xs break-words whitespace-pre-wrap">
                        {group.message || '—'}
                    </p>
                </section>
                <section className="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                    <span>
                        <span className="text-muted-foreground">
                            {t(`exceptions.kind.${group.context.kind}`)}:
                        </span>{' '}
                        {group.context.name}
                    </span>
                    {group.first_release !== null ? (
                        <span>
                            <span className="text-muted-foreground">
                                {t('exceptions.firstRelease')}:
                            </span>{' '}
                            <ReleaseLabel release={group.first_release} />
                        </span>
                    ) : null}
                    {group.last_release !== null ? (
                        <span>
                            <span className="text-muted-foreground">
                                {t('exceptions.lastRelease')}:
                            </span>{' '}
                            <ReleaseLabel release={group.last_release} />
                        </span>
                    ) : null}
                    {group.regressed_release !== null ? (
                        <Badge
                            variant="warning"
                            title={group.regressed_release}
                        >
                            {t('exceptions.regressedIn', {
                                release: shortRelease(group.regressed_release),
                            })}
                        </Badge>
                    ) : null}
                    {group.previous.length > 0 ? (
                        <span>
                            <span className="text-muted-foreground">
                                {t('exceptions.causedBy')}:
                            </span>{' '}
                            <span className="font-mono text-xs">
                                {group.previous.join(' ← ')}
                            </span>
                        </span>
                    ) : null}
                </section>
                <section className="flex flex-col gap-1">
                    <h3 className="text-sm font-medium">
                        {t('exceptions.stack')}
                    </h3>
                    <ol className="divide-y rounded-md border">
                        {group.frames.map((frame, index) => (
                            <li
                                key={index}
                                className={cn(
                                    'px-3 py-1.5 font-mono text-xs break-all',
                                    frame.inApp
                                        ? 'bg-accent/40 text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                <div>
                                    {frame.file ?? t('exceptions.internal')}
                                    {frame.line !== null
                                        ? `:${frame.line}`
                                        : ''}
                                </div>
                                {frame.function ? (
                                    <div className="opacity-80">
                                        {frame.function}
                                    </div>
                                ) : null}
                            </li>
                        ))}
                    </ol>
                    <p className="text-xs text-muted-foreground">
                        {t('exceptions.stackHint')}
                    </p>
                </section>
            </DrawerBody>
            <DrawerFooter className="flex flex-row flex-wrap justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="text-ai-text"
                    onClick={() => void copyWithToast(group.fix.prompt)}
                >
                    <Sparkles className="size-4" />
                    {t('fix.copyPrompt')}
                </Button>
                {canManage && group.status !== 'ignored' ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setStatus('ignored')}
                    >
                        {t('exceptions.ignore')}
                    </Button>
                ) : null}
                {canManage && group.status !== 'open' ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setStatus('open')}
                    >
                        {t('exceptions.reopen')}
                    </Button>
                ) : null}
                {canManage && group.status !== 'resolved' ? (
                    <Button type="button" onClick={() => setStatus('resolved')}>
                        {t('exceptions.resolve')}
                    </Button>
                ) : null}
            </DrawerFooter>
            {/* Last in the DOM so a key press that opened the drawer cannot land on it. */}
            <DrawerCloseButton />
        </DrawerContent>
    );
}
