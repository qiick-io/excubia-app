import { usePage } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { DataTableColumnHeader } from '@/components/admin/data-table-column-header';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useCallback } from 'react';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { getQueryParam } from '@/lib/admin-query-params';
import type { RuntimeRow } from '@/types';

export const RUNTIME_ROUTES_ID = 'runtime-routes';

const SORT_FIELDS = ['count', 'errors', 'average_ms', 'max_ms'] as const;
type SortField = (typeof SORT_FIELDS)[number];

const METRICS = {
    count: 'count',
    errors: 'errors',
    average_ms: 'averageMs',
    max_ms: 'maxMs',
} as const;

/** Match route sorting and server error filters to the URL used by the KPI tiles. */
export function RuntimeRoutesCard({
    rows,
    total,
    formatCount,
    formatMs,
    empty,
}: {
    rows: RuntimeRow[];
    total: number;
    formatCount: (value: number) => string;
    formatMs: (value: number | null) => string;
    empty: ReactNode;
}) {
    const { t } = useTranslation();
    const { url } = usePage();
    const visit = useFilterBarVisit({ only: ['runtime', 'rangeWindow'] });
    const serverSearch = getQueryParam(url, 'route_search') ?? '';
    const [search, setSearch] = useState(serverSearch);
    const visitSearch = useCallback(
        (value: string) => visit({ route_search: value }),
        [visit],
    );
    useDebouncedServerSearch(search.trim(), serverSearch, visitSearch);
    const isErrorsOnly = getQueryParam(url, 'server_errors') === '1';
    const sortId =
        SORT_FIELDS.find(
            (field) => field === getQueryParam(url, 'route_sort'),
        ) ?? 'count';
    const direction =
        getQueryParam(url, 'route_direction') === 'asc' ? 'asc' : 'desc';
    const titles: Record<SortField, string> = {
        count: t('runtime.count'),
        errors: t('runtime.serverErrors'),
        average_ms: t('runtime.average'),
        max_ms: t('runtime.max'),
    };
    const metricColumn = (id: SortField): ColumnDef<RuntimeRow> => ({
        id,
        accessorKey: METRICS[id],
        header: ({ column }) => (
            <DataTableColumnHeader
                column={column}
                title={titles[id]}
                className="justify-end"
            />
        ),
        meta: { cellClassName: 'text-right tabular-nums' },
        cell: ({ row }) => {
            const route = row.original;

            if (id === 'errors') {
                return (
                    <span
                        className={
                            route.errors > 0 ? 'text-destructive' : undefined
                        }
                    >
                        {formatCount(route.errors)}
                    </span>
                );
            }

            return id === 'count'
                ? formatCount(route.count)
                : formatMs(route[METRICS[id]]);
        },
    });
    const percentiles: ColumnDef<RuntimeRow>[] = rows.some(
        (row) => row.p50 !== null,
    )
        ? (['p50', 'p95', 'p99'] as const).map((id) => ({
              id,
              header: id,
              meta: {
                  headerClassName: 'text-right',
                  cellClassName: 'text-right tabular-nums',
              },
              cell: ({ row }) => formatMs(row.original[id]),
          }))
        : [];
    const columns: ColumnDef<RuntimeRow>[] = [
        {
            id: 'name',
            header: t('runtime.name'),
            meta: { cellClassName: 'max-w-[28rem] min-w-0' },
            cell: ({ row }) => (
                <>
                    <div className="truncate font-medium">
                        {String(row.original.route)}
                    </div>
                    <div className="truncate font-mono text-xs text-muted-foreground">
                        {String(row.original.method)}
                    </div>
                </>
            ),
        },
        metricColumn('count'),
        metricColumn('errors'),
        metricColumn('average_ms'),
        ...percentiles,
        metricColumn('max_ms'),
    ];
    const clearFilters = () => {
        setSearch('');
        visit({ server_errors: null, route_search: null });
    };

    return (
        <Card id={RUNTIME_ROUTES_ID} className="scroll-mt-4">
            <CardHeader className="pb-3">
                <CardTitle>{t('runtime.routes')}</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
                {total > rows.length ? (
                    <p className="text-sm text-muted-foreground">
                        {t('common.showingCount', {
                            shown: rows.length,
                            total,
                        })}
                    </p>
                ) : null}
                <FilterBar
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder={t('common.search')}
                    isDisabled={
                        rows.length === 0 &&
                        !isErrorsOnly &&
                        serverSearch === ''
                    }
                    filters={[
                        {
                            key: 'server_errors',
                            type: 'boolean',
                            label: t('runtime.errors'),
                        },
                    ]}
                    values={{ server_errors: isErrorsOnly }}
                    onValuesChange={(values) =>
                        visit({
                            server_errors:
                                values.server_errors === true ? '1' : null,
                        })
                    }
                    onClearAll={clearFilters}
                />
                {rows.length > 0 ? (
                    <CardTableScroll
                        label={t('runtime.routes')}
                        className="max-h-80"
                    >
                        <DataTable
                            isEmbedded
                            columns={columns}
                            data={rows}
                            getRowId={(row) =>
                                JSON.stringify([row.method, row.route])
                            }
                            sort={{ id: sortId, direction }}
                            onSortChange={(next) =>
                                visit({
                                    route_sort: next.id,
                                    route_direction: next.direction,
                                })
                            }
                        />
                    </CardTableScroll>
                ) : isErrorsOnly || serverSearch !== '' ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : (
                    empty
                )}
            </CardContent>
        </Card>
    );
}
