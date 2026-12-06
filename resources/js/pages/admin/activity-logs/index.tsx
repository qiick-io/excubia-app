import type { ColumnDef } from '@tanstack/react-table';
import { Head, router } from '@inertiajs/react';
import { Download, ScrollText } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    DataTable,
    dataTableExpandColumn,
} from '@/components/admin/data-table';
import { TruncatedText } from '@/components/admin/truncated-text';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import AppLayout from '@/layouts/app-layout';
import { listPerPageQuery } from '@/lib/list-per-page';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import type { RecordId } from '@/lib/record-id';
import type {
    FilterDefinition,
    FilterOption,
    FilterValues,
} from '@/lib/filter-bar';
import activityLogsRoutes from '@/routes/activity-logs';
import usersRoutes from '@/routes/users';
import type {
    AdminActivityLogRow,
    AdminUserRef,
    BreadcrumbItem,
    Paginated,
} from '@/types';
import { useDateFormat } from '@/lib/date-format';

/**
 * The users matching a search, from the users index the user pickers read (first page only:
 * the field is a filter, and typing narrows it).
 */
async function loadUserOptions(search: string): Promise<FilterOption[]> {
    const query = new URLSearchParams({ per_page: '20' });

    if (search !== '') {
        query.set('search', search);
    }

    const response = await fetch(`${usersRoutes.index.url()}?${query}`, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        return [];
    }

    const page = (await response.json()) as {
        data: Array<{
            id: RecordId;
            name?: string;
            first_name?: string;
            last_name?: string | null;
            email?: string;
        }>;
    };

    return page.data.map((user) => ({
        value: String(user.id),
        label:
            [user.first_name, user.last_name].filter(Boolean).join(' ') ||
            user.name ||
            user.email ||
            String(user.id),
    }));
}

type Filters = {
    search?: string;
    user_ids?: RecordId[];
    user_id?: RecordId | null;
    event?: string;
    log_name?: string;
    date_from?: string;
    date_to?: string;
};

function resolveInitialUserIds(filters: Filters): RecordId[] {
    if (Array.isArray(filters.user_ids) && filters.user_ids.length > 0) {
        return filters.user_ids;
    }

    if (filters.user_id !== null && filters.user_id !== undefined) {
        return [filters.user_id];
    }

    return [];
}

/**
 * Searchable activity log (`can-show-activity-logs`) with user, action, log and date filters and
 * expandable details (log, IP, changes). Copied from qiick-io/externa-core.
 */
export default function AdminActivityLogsIndex({
    activityLogs: activityLogsProp,
    users: usersProp,
    events = [],
    logNames = ['default', 'auth', 'settings'],
    filters = {},
    exportRowLimit = 10_000,
}: {
    activityLogs:
        | LaravelPaginated<AdminActivityLogRow>
        | Paginated<AdminActivityLogRow>;
    users: AdminUserRef[];
    events?: string[];
    logNames?: string[];
    filters?: Filters;
    exportRowLimit?: number;
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const activityLogs = normalizePaginated(activityLogsProp);
    const users = useMemo(() => usersProp ?? [], [usersProp]);
    const [search, setSearch] = useState(filters.search ?? '');
    const [userIds, setUserIds] = useState<RecordId[]>(() =>
        resolveInitialUserIds(filters),
    );
    const [event, setEvent] = useState(filters.event ?? '');
    const [logName, setLogName] = useState(filters.log_name ?? '');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [
            {
                title: t('activityLog.title'),
                href: activityLogsRoutes.index.url(),
            },
        ],
        [t],
    );

    const visit = useCallback(
        (overrides: Partial<Filters> = {}) => {
            const nextUserIds =
                overrides.user_ids !== undefined ? overrides.user_ids : userIds;
            const nextSearch =
                overrides.search !== undefined ? overrides.search : search;
            const nextEvent =
                overrides.event !== undefined ? overrides.event : event;
            const nextLogName =
                overrides.log_name !== undefined ? overrides.log_name : logName;
            const nextDateFrom =
                overrides.date_from !== undefined
                    ? overrides.date_from
                    : dateFrom;
            const nextDateTo =
                overrides.date_to !== undefined ? overrides.date_to : dateTo;

            router.get(
                activityLogsRoutes.index.url({
                    query: {
                        search: nextSearch || undefined,
                        user_ids:
                            nextUserIds && nextUserIds.length > 0
                                ? nextUserIds
                                : undefined,
                        event: nextEvent || undefined,
                        log_name: nextLogName || undefined,
                        date_from: nextDateFrom || undefined,
                        date_to: nextDateTo || undefined,
                        per_page: listPerPageQuery(activityLogs.per_page),
                    },
                }),
                {},
                { preserveState: true, preserveScroll: true },
            );
        },
        [
            search,
            userIds,
            event,
            logName,
            dateFrom,
            dateTo,
            activityLogs.per_page,
        ],
    );

    const onDebouncedSearch = useCallback(
        (value: string): void => {
            visit({ search: value || undefined });
        },
        [visit],
    );

    useDebouncedServerSearch(search, filters.search ?? '', onDebouncedSearch);

    const formatDate = (value: string): string => dates.dateTime(value);

    const eventLabel = (eventName: string | null | undefined): string => {
        if (!eventName) {
            return '—';
        }

        // An event without its own label still reads as words: `status_changed` → "Status changed".
        const humanized = eventName.replaceAll('_', ' ');

        return t(`activityLog.events.${eventName}`, {
            defaultValue:
                humanized.charAt(0).toUpperCase() + humanized.slice(1),
        });
    };

    const logNameLabel = (name: string): string =>
        t(`activityLog.logs.${name}`, { defaultValue: name });

    const renderChanges = (row: AdminActivityLogRow): string => {
        const hasChanges = row.changes && Object.keys(row.changes).length > 0;
        const meta = row.properties?.meta ?? {};
        const hasMeta = Object.keys(meta).length > 0;

        if (!hasChanges && !hasMeta) {
            return t('activityLog.noChanges');
        }

        if (hasChanges && hasMeta) {
            return JSON.stringify({ changes: row.changes, meta }, null, 2);
        }

        return JSON.stringify(hasChanges ? row.changes : meta, null, 2);
    };

    // Every filter is a field of the filter bar (app-ui hard rule 9). The user field searches
    // the users index as you type; the users the page already knows name the picked ones.
    const activityFilters: FilterDefinition[] = [
        {
            key: 'user',
            label: t('activityLog.columns.user'),
            type: 'user',
            options: users.map((user) => ({
                value: String(user.id),
                label: user.name || user.email,
            })),
            loadOptions: loadUserOptions,
        },
        {
            key: 'event',
            label: t('activityLog.columns.action'),
            type: 'select',
            options: events.map((eventName) => ({
                value: eventName,
                label: eventLabel(eventName),
            })),
        },
        {
            key: 'log',
            label: t('activityLog.logName'),
            type: 'select',
            options: logNames.map((name) => ({
                value: name,
                label: logNameLabel(name),
            })),
        },
        {
            key: 'date',
            label: t('activityLog.columns.date'),
            type: 'dateRange',
        },
    ];
    const applyActivityFilters = (next: FilterValues): void => {
        const nextUserIds = Array.isArray(next.user) ? next.user : [];
        const nextEvent = typeof next.event === 'string' ? next.event : '';
        const nextLogName = typeof next.log === 'string' ? next.log : '';
        const nextDate =
            typeof next.date === 'object' && !Array.isArray(next.date)
                ? next.date
                : { from: '', to: '' };

        setUserIds(nextUserIds);
        setEvent(nextEvent);
        setLogName(nextLogName);
        setDateFrom(nextDate.from);
        setDateTo(nextDate.to);
        visit({
            user_ids: nextUserIds,
            event: nextEvent,
            log_name: nextLogName,
            date_from: nextDate.from,
            date_to: nextDate.to,
        });
    };

    const columns: ColumnDef<AdminActivityLogRow>[] = [
        dataTableExpandColumn<AdminActivityLogRow>({
            expandLabel: t('activityLog.expand'),
            collapseLabel: t('activityLog.collapse'),
        }),
        {
            id: 'created_at',
            header: t('activityLog.columns.date'),
            meta: { cellClassName: 'text-sm whitespace-nowrap tabular-nums' },
            cell: ({ row }) => formatDate(row.original.created_at),
        },
        {
            id: 'user',
            header: t('activityLog.columns.user'),
            cell: ({ row }) =>
                row.original.causer ? (
                    <div className="text-sm">
                        <div>{row.original.causer.name}</div>
                        <div className="text-xs text-muted-foreground">
                            {row.original.causer.email}
                        </div>
                    </div>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('activityLog.system')}
                    </span>
                ),
        },
        {
            id: 'action',
            header: t('activityLog.columns.action'),
            cell: ({ row }) => (
                <Badge variant="secondary">
                    {eventLabel(row.original.event)}
                </Badge>
            ),
        },
        {
            id: 'description',
            header: t('activityLog.columns.description'),
            meta: { cellClassName: 'max-w-xs text-sm' },
            cell: ({ row }) => (
                <TruncatedText
                    text={
                        // Model events store their event name as the description ("created").
                        row.original.description === row.original.event
                            ? eventLabel(row.original.event)
                            : row.original.description || '—'
                    }
                />
            ),
        },
        {
            id: 'subject',
            header: t('activityLog.columns.subject'),
            meta: { cellClassName: 'text-sm' },
            cell: ({ row }) =>
                row.original.subject ? (
                    <>
                        {row.original.subject.type} {row.original.subject.label}
                    </>
                ) : (
                    '—'
                ),
        },
    ];

    const hasActiveFilters =
        search !== '' ||
        userIds.length > 0 ||
        event !== '' ||
        logName !== '' ||
        dateFrom !== '' ||
        dateTo !== '';
    const isListEmpty = (activityLogs.data ?? []).length === 0;
    const isFirstUse = isListEmpty && !hasActiveFilters;

    const exportUrl = (format: 'csv' | 'json'): string =>
        activityLogsRoutes.export.url({
            query: {
                format,
                search: search || undefined,
                user_ids: userIds.length > 0 ? userIds : undefined,
                event: event || undefined,
                log_name: logName || undefined,
                date_from: dateFrom || undefined,
                date_to: dateTo || undefined,
            },
        });

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" asChild>
                        <a href={exportUrl('csv')}>
                            <Download className="mr-1 size-4" />
                            {t('activityLog.exportCsv')}
                        </a>
                    </Button>
                    <Button type="button" variant="outline" asChild>
                        <a href={exportUrl('json')}>
                            <Download className="mr-1 size-4" />
                            {t('activityLog.exportJson')}
                        </a>
                    </Button>
                </div>
            }
        >
            <Head title={t('activityLog.title')} />

            <PageLayout
                filters={
                    <FilterBar
                        isDisabled={isFirstUse}
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('activityLog.searchPlaceholder')}
                        filters={activityFilters}
                        values={{
                            user: userIds.map(String),
                            event: event || undefined,
                            log: logName || undefined,
                            date: { from: dateFrom, to: dateTo },
                        }}
                        onValuesChange={applyActivityFilters}
                    />
                }
            >
                {isFirstUse ? (
                    <PageEmptyState
                        icon={ScrollText}
                        title={t('activityLog.emptyFirstTitle')}
                        description={t('activityLog.emptyFirstDescription', {
                            limit: exportRowLimit,
                        })}
                    />
                ) : isListEmpty ? (
                    <FilterBarNoResults
                        onClearAll={() => {
                            setSearch('');
                            setUserIds([]);
                            setEvent('');
                            setLogName('');
                            setDateFrom('');
                            setDateTo('');
                            visit({
                                search: '',
                                user_ids: [],
                                event: '',
                                log_name: '',
                                date_from: '',
                                date_to: '',
                            });
                        }}
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={activityLogs.data ?? []}
                        getRowId={(row) => row.public_id}
                        pagination={activityLogs}
                        renderExpandedRow={(row) => (
                            <div className="space-y-3 py-2">
                                <div className="grid gap-2 text-sm sm:grid-cols-2">
                                    <div>
                                        <span className="text-muted-foreground">
                                            {t('activityLog.logName')}:
                                        </span>{' '}
                                        {logNameLabel(
                                            row.log_name ?? 'default',
                                        )}
                                    </div>
                                    <div>
                                        <span className="text-muted-foreground">
                                            {t('activityLog.ipAddress')}:
                                        </span>{' '}
                                        {row.properties.ip ?? '—'}
                                    </div>
                                </div>
                                <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
                                    {renderChanges(row)}
                                </pre>
                            </div>
                        )}
                    />
                )}
            </PageLayout>
        </AppLayout>
    );
}
