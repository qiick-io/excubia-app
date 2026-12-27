import { Head, router } from '@inertiajs/react';
import { Download, ScrollText } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { activityEventLabel as eventLabel } from '@/lib/activity-event-label';
import { toast } from '@/lib/toast';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { PageLayout } from '@/components/layout/page-layout';
import { Button } from '@/components/ui/button';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import AppLayout from '@/layouts/app-layout';
import { identityFetch } from '@/lib/identity-confirmation';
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
import {
    ActivityLogExpandedRow,
    activityLogColumns,
    logNameLabel,
} from './activity-log-columns';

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
                label: eventLabel(t, eventName),
            })),
        },
        {
            key: 'log',
            label: t('activityLog.logName'),
            type: 'select',
            options: logNames.map((name) => ({
                value: name,
                label: logNameLabel(t, name),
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

    const columns = activityLogColumns({ t, dates });

    const hasActiveFilters =
        search !== '' ||
        userIds.length > 0 ||
        event !== '' ||
        logName !== '' ||
        dateFrom !== '' ||
        dateTo !== '';
    const isListEmpty = (activityLogs.data ?? []).length === 0;
    const isFirstUse = isListEmpty && !hasActiveFilters;

    const [isExporting, setIsExporting] = useState(false);

    const downloadActivity = async (format: 'csv' | 'json'): Promise<void> => {
        if (isExporting) {
            return;
        }

        const url = activityLogsRoutes.export.url({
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

        setIsExporting(true);
        try {
            const response = await identityFetch(url, {
                headers: { Accept: 'application/json' },
            });
            const attachment = response.headers.get('Content-Disposition');
            if (!response.ok || !attachment) {
                toast.error(t('activityLog.exportFailed'));

                return;
            }

            const fileUrl = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = fileUrl;
            link.download =
                attachment.match(
                    /filename="?(activity-logs-[0-9-]+\.(?:csv|json))"?/i,
                )?.[1] ?? `activity-logs.${format}`;
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(fileUrl), 0);
        } catch (error) {
            if (
                !(error instanceof DOMException && error.name === 'AbortError')
            ) {
                toast.error(t('activityLog.exportFailed'));
            }
        } finally {
            setIsExporting(false);
        }
    };

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        aria-disabled={isExporting}
                        onClick={() => void downloadActivity('csv')}
                    >
                        <Download aria-hidden="true" />
                        {t('activityLog.exportCsv')}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        aria-disabled={isExporting}
                        onClick={() => void downloadActivity('json')}
                    >
                        <Download aria-hidden="true" />
                        {t('activityLog.exportJson')}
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
                            <ActivityLogExpandedRow row={row} t={t} />
                        )}
                    />
                )}
            </PageLayout>
        </AppLayout>
    );
}
