import { CollectionCoverage } from '@/components/admin/collection-coverage';
import type { ColumnDef } from '@tanstack/react-table';
import { router } from '@inertiajs/react';
import { ExternalLink, ListChecks, Sparkles, UserCheck } from 'lucide-react';
import { useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    DataTableRowActions,
    dataTableSelectColumn,
    type DataTableSort,
} from '@/components/admin/data-table';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageLayout } from '@/components/layout/page-layout';
import { checkLabel, FindingDrawer } from '@/components/reports/check-details';
import {
    AssigneeRowActions,
    assigneeColumn,
    saveAssignee,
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
import { SeverityBadge } from '@/components/reports/severity-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useDrawerDeepLink } from '@/hooks/use-drawer-deep-link';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { useListShortcuts } from '@/hooks/use-list-shortcuts';
import projectsRoutes from '@/routes/projects';
import type { IssueRow, LifecycleRow } from '@/types';
import { patchLocationQuery } from '@/lib/admin-query-params';
import { relativeTime, findingKey } from '@/lib/report-format';
import { useDateFormat } from '@/lib/date-format';
import { useFindingFilters } from '@/components/projects/use-finding-filters';
import type { FindingInbox } from '@/components/projects/use-finding-filters';

/**
 * The findings across reports (#18), problems first, as an admin list: search and filters
 * (lifecycle status, severity, group, check) on the left, the table in a TablePanel (app-ui
 * `docs/list-page.md`), and a detail drawer with the check's explanation, structured details,
 * lifecycle and history (`?finding=<key>` opens it, also beyond the page). Open findings include
 * those whose check did not run in the latest report. The server filters, sorts and paginates. The
 * assignee column (avatar or "Unassigned") sorts, its facet filters, and each row can be assigned
 * from its actions (#332).
 */
export function FindingsView({
    inbox,
    linkedFinding,
    fixes,
    projectId,
    latestReceivedAt,
    canDismiss,
    assignees,
}: {
    inbox: FindingInbox;
    /** The finding `?finding=` points at, whatever the page and filters are. */
    linkedFinding: LifecycleRow | null;
    fixes: Record<string, FindingFix>;
    projectId: string;
    latestReceivedAt: string | null;
    canDismiss: boolean;
    assignees: AssigneeOption[];
}) {
    const { t, i18n } = useTranslation();
    const dates = useDateFormat();
    const rows = inbox.findings.data;
    const { status, direction, search: serverSearch } = inbox.filters;
    const currentUserId = useCurrentUserId();
    const [search, setSearch] = useState(serverSearch);
    const {
        definitions,
        values,
        toParams,
        savedViews,
        activeSavedViewId,
        hasActiveFilters,
    } = useFindingFilters(inbox, assignees);
    const sort: DataTableSort | undefined =
        direction === null ? undefined : { id: 'assignee', direction };
    const copyWithToast = useCopyWithToast();
    const [selected, setSelected] = useState<string[]>([]);
    const [openKey, setOpenKey] = useState<string | null>(null);
    // `?finding=` holds the row key, or the fingerprint the global search links with (#619).
    const openFinding =
        [...(linkedFinding === null ? [] : [linkedFinding]), ...rows].find(
            (row) => findingKey(row) === openKey || row.fingerprint === openKey,
        ) ?? null;
    const { syncEdit, syncClosed } = useDrawerDeepLink({
        editParam: 'finding',
        onEdit: setOpenKey,
    });
    const visitFilters = useFilterBarVisit({
        only: ['findingInbox', 'linkedFinding', 'findingFixes'],
        onSuccess: () => setSelected([]),
    });
    const visitSearch = useCallback(
        (value: string) => visitFilters({ search: value }),
        [visitFilters],
    );
    useDebouncedServerSearch(search.trim(), serverSearch, visitSearch);
    const clearAllFilters = (): void => {
        setSearch('');
        visitFilters({ ...toParams({}), search: null });
    };

    // Keyboard triage (#277): j / k, Enter, x, a assign to me.
    const listShortcuts = useListShortcuts({
        rows,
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
                    patchLocationQuery({ finding_history: null });
                }
            }}
        >
            <PageLayout
                filters={
                    <FilterBar
                        views={savedViews}
                        activeViewId={activeSavedViewId}
                        filters={definitions}
                        values={values}
                        onValuesChange={(next) => visitFilters(toParams(next))}
                        onClearAll={clearAllFilters}
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('report.searchFindings')}
                        selectedCount={selected.length}
                        onClearSelection={() => setSelected([])}
                        bulkAiAction={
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
                                <Sparkles
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('fix.copyPromptForSelected', {
                                    count: selectedFixes.length,
                                })}
                            </Button>
                        }
                        bulkActions={
                            canAssignToMe
                                ? [
                                      {
                                          id: 'assign-me',
                                          label: t('findings.assignToMe'),
                                          icon: UserCheck,
                                          onSelect: assignSelectionToMe,
                                      },
                                  ]
                                : []
                        }
                    />
                }
            >
                <CollectionCoverage
                    shown={inbox.checks.length}
                    total={inbox.checkOptionsTotal}
                    label={t('findings.check')}
                />
                <CollectionCoverage
                    shown={inbox.assignees.length}
                    total={inbox.assigneeOptionsTotal}
                    label={t('assignee.column')}
                />
                {rows.length === 0 && hasActiveFilters ? (
                    <FilterBarNoResults onClearAll={clearAllFilters} />
                ) : rows.length === 0 ? (
                    <PageEmptyState
                        icon={ListChecks}
                        title={
                            status === 'resolved'
                                ? t('findings.noResolved')
                                : t('report.noIssues')
                        }
                        description={
                            status === 'resolved'
                                ? t('findings.noResolvedDescription')
                                : t('report.noIssuesDescription')
                        }
                    />
                ) : (
                    <DataTable
                        columns={findingColumns}
                        data={rows}
                        getRowId={findingKey}
                        pagination={inbox.findings}
                        sort={sort}
                        onSortChange={(next) =>
                            visitFilters({
                                sort: next.id,
                                direction: next.direction,
                            })
                        }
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
