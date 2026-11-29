import type { ColumnDef } from '@tanstack/react-table';
import { router } from '@inertiajs/react';
import {
    ExternalLink,
    ListChecks,
    SearchX,
    Sparkles,
    UserCheck,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    DataTableRowActions,
    dataTableSelectColumn,
} from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { EmptyStatus } from '@/components/empty-status';
import { FilterBar } from '@/components/admin/filter-bar';
import type { FilterBarView } from '@/components/admin/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import { PageLayout } from '@/components/layout/page-layout';
import {
    CHECK_CATEGORIES,
    checkLabel,
    FindingDrawer,
} from '@/components/reports/check-details';
import {
    assigneeFilterDefinition,
    AssigneeRowActions,
    assigneeColumn,
    isAssignedToMeLinked,
    matchesAssigneeFilter,
    saveAssignee,
    sortByAssignee,
    useAssigneeFilter,
    useAssigneeSort,
    useCurrentUserId,
    type AssigneeOption,
} from '@/components/reports/assignee-select';
import { LifecycleBadges } from '@/components/reports/finding-lifecycle';
import type { FindingFix } from '@/components/reports/fix-actions';
import {
    combinedPrompt,
    FixActions,
    useCopyWithToast,
} from '@/components/reports/fix-actions';
import { SEVERITIES, SeverityBadge } from '@/components/reports/severity-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useListShortcuts } from '@/hooks/use-list-shortcuts';
import {
    getQueryParam,
    locationPageUrl,
    patchLocationQuery,
} from '@/lib/admin-query-params';
import { isFirstSeenWithinLastDay, savedViewHref } from '@/lib/inbox-views';
import projectsRoutes from '@/routes/projects';
import type { CheckCategory, IssueRow, LifecycleRow, Severity } from '@/types';
import { relativeTime, findingKey } from '@/lib/report-format';
import { useDateFormat } from '@/lib/date-format';

type FindingStatusFilter = LifecycleRow['lifecycle']['status'] | 'all';

const FINDING_STATUS_FILTERS: readonly FindingStatusFilter[] = [
    'open',
    'dismissed',
    'resolved',
    'all',
];

/** The Findings tab's status filter from `?status=` (#276), open by default. */
function findingStatusFromUrl(): FindingStatusFilter {
    const value = getQueryParam(locationPageUrl(), 'status');

    return FINDING_STATUS_FILTERS.includes(value as FindingStatusFilter)
        ? (value as FindingStatusFilter)
        : 'open';
}

/**
 * The findings across reports (#18), problems first, as an admin list: search and filters
 * (lifecycle status, severity, group, check) on the left, the table in a TablePanel (app-ui
 * `docs/list-page.md`), and a detail drawer with the check's explanation, structured details,
 * lifecycle and history (`?finding=<key>` opens it). Open findings include those whose check did
 * not run in the latest report. Filtering happens in the browser: the list is small. The assignee
 * column (avatar or "Unassigned") sorts, its facet filters, and each row can be assigned from its
 * actions (#332).
 */
export function FindingsView({
    rows,
    fixes,
    projectId,
    latestReceivedAt,
    canDismiss,
    assignees,
}: {
    rows: LifecycleRow[];
    fixes: Record<string, FindingFix>;
    projectId: number;
    latestReceivedAt: string | null;
    canDismiss: boolean;
    assignees: AssigneeOption[];
}) {
    const { t, i18n } = useTranslation();
    const dates = useDateFormat();
    const [status, setStatusFilter] =
        useState<FindingStatusFilter>(findingStatusFromUrl);
    const currentUserId = useCurrentUserId();
    const [isMine, setIsMineFilter] = useState(isAssignedToMeLinked);
    const [assigneeFilter, setAssigneeFilter] = useAssigneeFilter();
    const [sort, setSort] = useAssigneeSort();
    const [isNewOnly, setIsNewOnly] = useState(
        () => getQueryParam(locationPageUrl(), 'new') === '24h',
    );
    // The filters live in the URL (#276), so a saved view is a link and a view can be shared.
    const setStatus = (value: FindingStatusFilter): void => {
        setStatusFilter(value);
        patchLocationQuery({ status: value === 'open' ? null : value });
    };
    const setIsMine = (value: boolean): void => {
        setIsMineFilter(value);
        patchLocationQuery({ assigned: value ? 'me' : null });
    };
    const copyWithToast = useCopyWithToast();
    const [selected, setSelected] = useState<string[]>([]);
    const [search, setSearch] = useState('');
    const [severity, setSeverity] = useState<Severity | 'all'>('all');
    const [category, setCategory] = useState<CheckCategory | 'all'>('all');
    const [checkId, setCheckId] = useState('all');
    const [openKey, setOpenKey] = useState<string | null>(null);
    const openFinding = rows.find((row) => findingKey(row) === openKey) ?? null;
    const { syncEdit, syncClosed } = useDrawerDeepLink({
        editParam: 'finding',
        onEdit: setOpenKey,
    });

    const checks = useMemo(
        () =>
            [
                ...new Map(
                    rows.map((row) => [
                        row.checkId,
                        checkLabel(t, row.checkId, row.checkName),
                    ]),
                ),
            ].map(([id, name]) => ({ id, name })),
        [rows, t],
    );
    const categories = CHECK_CATEGORIES.filter((item) =>
        rows.some((row) => row.category === item),
    );

    const needle = search.trim().toLowerCase();
    const matching = rows.filter(
        (row) =>
            (status === 'all' || row.lifecycle.status === status) &&
            (!isMine || row.lifecycle.assignee?.id === currentUserId) &&
            matchesAssigneeFilter(row.lifecycle.assignee, assigneeFilter) &&
            (!isNewOnly ||
                isFirstSeenWithinLastDay(row.lifecycle.firstSeenAt)) &&
            (severity === 'all' || row.severity === severity) &&
            (category === 'all' || row.category === category) &&
            (checkId === 'all' || row.checkId === checkId) &&
            (needle === '' ||
                `${row.subject} ${row.message} ${row.advisoryId ?? ''}`
                    .toLowerCase()
                    .includes(needle)),
    );
    const filtered = sortByAssignee(
        matching,
        sort,
        (row) => row.lifecycle.assignee,
    );
    const hasActiveFilters =
        needle !== '' ||
        (status !== 'open' && status !== 'resolved') ||
        isMine ||
        assigneeFilter.length > 0 ||
        isNewOnly ||
        severity !== 'all' ||
        category !== 'all' ||
        checkId !== 'all';

    const openRows = rows.filter((row) => row.lifecycle.status === 'open');
    const savedViews: FilterBarView[] = [
        {
            id: 'open',
            label: t('findings.views.open'),
            href: savedViewHref({}),
            count: openRows.length,
        },
        {
            id: 'mine',
            label: t('findings.views.mine'),
            href: savedViewHref({ assigned: 'me' }),
            count: openRows.filter(
                (row) => row.lifecycle.assignee?.id === currentUserId,
            ).length,
        },
        {
            id: 'new',
            label: t('findings.views.new'),
            href: savedViewHref({ new: '24h' }),
            count: openRows.filter((row) =>
                isFirstSeenWithinLastDay(row.lifecycle.firstSeenAt),
            ).length,
        },
    ];
    const hasOtherFilters =
        status !== 'open' ||
        needle !== '' ||
        assigneeFilter.length > 0 ||
        severity !== 'all' ||
        category !== 'all' ||
        checkId !== 'all';
    const activeSavedViewId = hasOtherFilters
        ? undefined
        : isMine && !isNewOnly
          ? 'mine'
          : isNewOnly && !isMine
            ? 'new'
            : !isMine && !isNewOnly
              ? 'open'
              : undefined;
    // Every filter is a field of the filter bar (app-ui hard rule 9); the list filters in the
    // browser, and status, assignee, assigned to me and new stay in the URL (#276).
    const findingFilters: FilterDefinition[] = [
        {
            key: 'status',
            label: t('findings.statusFilter'),
            type: 'select',
            defaultValue: 'open',
            options: FINDING_STATUS_FILTERS.map((item) => ({
                value: item,
                label: t(`findings.status.${item}`),
            })),
        },
        assigneeFilterDefinition(
            { column: t('assignee.column'), none: t('assignee.none') },
            assignees,
            rows.map((row) => row.lifecycle.assignee),
        ),
        { key: 'mine', label: t('assignee.mine'), type: 'boolean' },
        { key: 'new', label: t('findings.views.new'), type: 'boolean' },
        {
            key: 'severity',
            label: t('report.severityLabel'),
            type: 'select',
            options: SEVERITIES.map((item) => ({
                value: item,
                label: t(`report.severity.${item}`),
            })),
        },
        {
            key: 'category',
            label: t('checks.categoryLabel'),
            type: 'select',
            options: categories.map((item) => ({
                value: item,
                label: t(`checks.category.${item}`),
            })),
        },
        {
            key: 'check',
            label: t('report.check'),
            type: 'select',
            options: checks.map((check) => ({
                value: check.id,
                label: check.name,
            })),
        },
    ];
    const findingFilterValues: FilterValues = {
        status,
        assignee: assigneeFilter,
        mine: isMine,
        new: isNewOnly,
        severity: severity === 'all' ? undefined : severity,
        category: category === 'all' ? undefined : category,
        check: checkId === 'all' ? undefined : checkId,
    };
    const applyFindingFilters = (next: FilterValues): void => {
        const nextAssignees = Array.isArray(next.assignee) ? next.assignee : [];
        const isNextNewOnly = next.new === true;

        setStatus((next.status as FindingStatusFilter | undefined) ?? 'open');
        setIsMine(next.mine === true);
        setIsNewOnly(isNextNewOnly);
        patchLocationQuery({ new: isNextNewOnly ? '24h' : null });
        setSeverity((next.severity as Severity | undefined) ?? 'all');
        setCategory((next.category as CheckCategory | undefined) ?? 'all');
        setCheckId(typeof next.check === 'string' ? next.check : 'all');

        if (nextAssignees.join(',') !== assigneeFilter.join(',')) {
            setAssigneeFilter(nextAssignees);
        }
    };

    // Keyboard triage (#277): j / k, Enter, x, a assign to me.
    const listShortcuts = useListShortcuts({
        rows: filtered,
        getRowId: findingKey,
        isEnabled: openFinding === null,
        onOpen: (row) => {
            setOpenKey(findingKey(row));
            syncEdit(findingKey(row));
        },
        onToggleSelect: (row) => {
            const key = findingKey(row);
            setSelected((current) =>
                current.includes(key)
                    ? current.filter((item) => item !== key)
                    : [...current, key],
            );
        },
        secondaryAction: {
            keys: 'a',
            description: t('findings.assignToMe'),
            isEnabled:
                canDismiss &&
                currentUserId !== null &&
                assignees.some((option) => option.id === currentUserId),
            handler: (row) =>
                saveAssignee(
                    projectsRoutes.findings.assignee.url({
                        project: projectId,
                        finding: row.lifecycle.id,
                    }),
                    currentUserId,
                ),
        },
    });
    const selectedFindingIds = rows
        .filter((row) => selected.includes(findingKey(row)))
        .map((row) => row.lifecycle.id);
    const canAssignToMe =
        canDismiss &&
        currentUserId !== null &&
        assignees.some((option) => option.id === currentUserId);
    const assignSelectionToMe = (): void => {
        router.put(
            projectsRoutes.findings.bulk.assignee.url(projectId),
            { ids: selectedFindingIds, assigned_user_id: currentUserId },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setSelected([]),
            },
        );
    };
    const selectedFixes = selected
        .map((key) => fixes[key])
        .filter((fix): fix is FindingFix => fix !== undefined);

    const findingColumns: ColumnDef<LifecycleRow>[] = [
        dataTableSelectColumn<LifecycleRow>({
            selectAllLabel: t('a11y.selectAll'),
            getRowLabel: (row) => t('fix.select', { subject: row.subject }),
        }),
        {
            id: 'severityLabel',
            header: t('report.severityLabel'),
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
            id: 'subject',
            header: t('report.subject'),
            meta: {
                cellClassName: 'max-w-[16rem]',
            },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <button
                            type="button"
                            data-test="finding-subject"
                            className="block max-w-full truncate text-left font-medium underline-offset-4 hover:underline"
                            onClick={() => {
                                setOpenKey(findingKey(row));
                                syncEdit(findingKey(row));
                            }}
                        >
                            {detailText(row, 'package') ?? row.subject}
                        </button>
                        <div className="truncate text-xs text-muted-foreground">
                            {checkLabel(t, row.checkId, row.checkName)}
                        </div>
                    </>
                );
            },
        },
        {
            id: 'installed',
            header: t('report.installed'),
            meta: { cellClassName: 'font-mono text-xs' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return <>{detailText(row, 'lockedVersion') ?? '—'}</>;
            },
        },
        {
            id: 'fixedIn',
            header: t('report.fixedIn'),
            meta: { cellClassName: 'font-mono text-xs whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return <>{detailList(row, 'fixedVersions') ?? '—'}</>;
            },
        },
        {
            id: 'message',
            header: t('report.message'),
            meta: { cellClassName: 'min-w-[16rem] whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        {row.message}
                        {row.evidenceUrl ? (
                            <a
                                href={row.evidenceUrl}
                                target="_blank"
                                rel="noreferrer noopener"
                                className="ml-1 inline-flex items-center gap-0.5 text-primary underline underline-offset-4"
                            >
                                {t('report.evidence')}
                                <ExternalLink className="size-3" aria-hidden />
                            </a>
                        ) : null}
                    </>
                );
            },
        },
        {
            id: 'fixHint',
            header: t('report.fixHint'),
            meta: {
                cellClassName:
                    'min-w-[14rem] font-mono text-xs whitespace-normal',
            },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return <>{row.fixHint}</>;
            },
        },
        assigneeColumn<LifecycleRow>(
            t('assignee.column'),
            (row) => row.lifecycle.assignee,
        ),
        {
            id: 'firstSeen',
            header: t('findings.firstSeen'),
            meta: { cellClassName: 'min-w-[10rem] whitespace-normal' },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <>
                        <time
                            dateTime={row.lifecycle.firstSeenAt}
                            title={dates.dateTime(row.lifecycle.firstSeenAt)}
                            className="text-sm"
                        >
                            {relativeTime(
                                row.lifecycle.firstSeenAt,
                                i18n.language,
                            )}
                        </time>
                        <div className="mt-1 flex flex-wrap gap-1">
                            {row.lifecycle.resolvedAt !== null ? (
                                <Badge variant="success">
                                    {t('findings.fixedOn', {
                                        date: dates.dateTime(
                                            row.lifecycle.resolvedAt,
                                        ),
                                    })}
                                </Badge>
                            ) : null}
                            <LifecycleBadges lifecycle={row.lifecycle} />
                        </div>
                        {row.lifecycle.status !== 'resolved' &&
                        latestReceivedAt !== null &&
                        Date.parse(row.lifecycle.lastSeenAt) <
                            Date.parse(latestReceivedAt) ? (
                            <div className="mt-1 text-xs text-muted-foreground">
                                {t('findings.notInLatest')}
                            </div>
                        ) : null}
                    </>
                );
            },
        },
        {
            size: 72,
            id: 'actions',
            header: t('findings.actions'),
            meta: {
                headerClassName: 'w-[1%] text-right',
                cellClassName: 'text-right',
                isRowClickIgnored: true,
            },
            cell: ({ row: tableRow }) => {
                const row = tableRow.original;

                return (
                    <DataTableRowActions label={t('findings.actions')}>
                        {canDismiss ? (
                            <AssigneeRowActions
                                url={projectsRoutes.findings.assignee.url({
                                    project: projectId,
                                    finding: row.lifecycle.id,
                                })}
                                itemLabel={
                                    detailText(row, 'package') ?? row.subject
                                }
                                assignee={row.lifecycle.assignee}
                                options={assignees}
                            />
                        ) : null}
                        <FixActions fix={fixes[findingKey(row)]} />
                    </DataTableRowActions>
                );
            },
        },
    ];

    return (
        <Drawer
            direction="right"
            open={openFinding !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setOpenKey(null);
                    syncClosed();
                }
            }}
        >
            <PageLayout
                filters={
                    <FilterBar
                        views={savedViews}
                        activeViewId={activeSavedViewId}
                        filters={findingFilters}
                        values={findingFilterValues}
                        onValuesChange={applyFindingFilters}
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('report.searchFindings')}
                        selectedCount={selected.length}
                        onClearSelection={() => setSelected([])}
                        bulkActions={
                            <>
                                {canAssignToMe ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        data-test="bulk-assign-me"
                                        onClick={assignSelectionToMe}
                                    >
                                        <UserCheck
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        {t('findings.assignToMe')}
                                    </Button>
                                ) : null}
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="text-ai-text"
                                    onClick={() =>
                                        void copyWithToast(
                                            combinedPrompt(selectedFixes),
                                        )
                                    }
                                >
                                    <Sparkles className="size-4" />
                                    {t('fix.copyPromptForSelected', {
                                        count: selectedFixes.length,
                                    })}
                                </Button>
                            </>
                        }
                    />
                }
            >
                {filtered.length === 0 ? (
                    <PageEmptyState
                        icon={hasActiveFilters ? SearchX : ListChecks}
                        title={
                            <EmptyStatus>
                                {hasActiveFilters
                                    ? t('report.noMatchingFindings')
                                    : status === 'resolved'
                                      ? t('findings.noResolved')
                                      : t('report.noIssues')}
                            </EmptyStatus>
                        }
                        description={
                            hasActiveFilters
                                ? t('report.noMatchingFindingsDescription')
                                : status === 'resolved'
                                  ? t('findings.noResolvedDescription')
                                  : t('report.noIssuesDescription')
                        }
                        action={
                            hasActiveFilters ? (
                                <Button
                                    type="button"
                                    onClick={() => {
                                        setSearch('');
                                        setIsMine(false);
                                        setAssigneeFilter([]);
                                        setIsNewOnly(false);
                                        patchLocationQuery({ new: null });
                                        setStatus('open');
                                        setSeverity('all');
                                        setCategory('all');
                                        setCheckId('all');
                                    }}
                                >
                                    {t('common.clearFilters')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <DataTable
                        columns={findingColumns}
                        data={filtered}
                        getRowId={findingKey}
                        sort={sort}
                        onSortChange={setSort}
                        columnPinning={{
                            left: ['select', 'subject'],
                            right: ['actions'],
                        }}
                        getRowProps={listShortcuts.getActiveRowProps}
                        rowSelection={Object.fromEntries(
                            selected.map((key) => [key, true]),
                        )}
                        onRowSelectionChange={(updater) => {
                            const current = Object.fromEntries(
                                selected.map((key) => [key, true]),
                            );
                            const next =
                                typeof updater === 'function'
                                    ? updater(current)
                                    : updater;
                            setSelected(
                                Object.keys(next).filter((key) => next[key]),
                            );
                        }}
                    />
                )}
            </PageLayout>
            {openFinding ? (
                <FindingDrawer
                    finding={openFinding}
                    fix={fixes[findingKey(openFinding)]}
                    lifecycle={openFinding.lifecycle}
                    projectId={projectId}
                    canDismiss={canDismiss}
                    assignees={assignees}
                />
            ) : null}
        </Drawer>
    );
}

function detailText(row: IssueRow, key: string): string | null {
    const value = row.details?.[key];

    return typeof value === 'string' && value !== '' ? value : null;
}

function detailList(row: IssueRow, key: string): string | null {
    const value = row.details?.[key];

    return Array.isArray(value) && value.length > 0
        ? value.filter((item) => typeof item === 'string').join(', ')
        : null;
}
