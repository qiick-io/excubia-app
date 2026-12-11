import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { getQueryParam } from '@/lib/admin-query-params';
import { cn } from '@/lib/utils';
import {
    RUNTIMES,
    RuntimeSupportBadge,
    supportStatus,
} from '@/components/reports/runtime-support';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { HealthReportSummary } from '@/types';
import { useDateFormat } from '@/lib/date-format';

/** Each runtime of the latest report, its version and its security support. */
export function RuntimesCard({
    latest,
    className,
}: {
    latest: HealthReportSummary;
    className?: string;
}) {
    const { t } = useTranslation();
    const dates = useDateFormat();
    const visit = useFilterBarVisit();
    const [search, setSearch] = useState('');
    const support =
        getQueryParam(usePage().url, 'support') === 'supported'
            ? 'supported'
            : undefined;
    const clearFilters = () => {
        setSearch('');
        visit({ support: null });
    };
    const runtimes = RUNTIMES.filter((name) => {
        const runtime = latest.runtime?.[name];
        const label = `${t(`report.runtime.${name}`)} ${runtime?.version ?? ''}`;

        return (
            (support === undefined ||
                supportStatus(runtime?.security_support_ends_on) === support) &&
            label.toLowerCase().includes(search.trim().toLowerCase())
        );
    });
    return (
        <Card id="report-runtimes" className={cn('scroll-mt-4', className)}>
            <CardHeader className="pb-3">
                <CardTitle>{t('report.runtime.title')}</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
                <FilterBar
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder={t('common.search')}
                    isDisabled={latest.runtime === null}
                    filters={[
                        {
                            key: 'support',
                            type: 'select',
                            label: t('report.runtime.status'),
                            options: [
                                {
                                    value: 'supported',
                                    label: t('report.support.supported'),
                                },
                            ],
                        },
                    ]}
                    values={{ support }}
                    onValuesChange={(values) =>
                        visit({
                            support:
                                values.support === 'supported'
                                    ? 'supported'
                                    : null,
                        })
                    }
                    onClearAll={clearFilters}
                />
                {latest.runtime === null ? (
                    <p className="text-sm text-muted-foreground">
                        {t('report.runtime.unavailable')}
                    </p>
                ) : runtimes.length === 0 ? (
                    <FilterBarNoResults onClearAll={clearFilters} />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('report.runtime.name')}
                                </TableHead>
                                <TableHead>
                                    {t('report.runtime.version')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('report.runtime.securityUntil')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('report.runtime.status')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {runtimes.map((name) => {
                                const runtime = latest.runtime?.[name] ?? null;

                                return (
                                    <TableRow key={name}>
                                        <TableCell className="font-medium">
                                            {t(`report.runtime.${name}`)}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {runtime?.version ?? '—'}
                                            {runtime?.cycle ? (
                                                <span className="ml-1 text-muted-foreground">
                                                    ({runtime.cycle})
                                                </span>
                                            ) : null}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {runtime?.security_support_ends_on
                                                ? dates.day(
                                                      runtime.security_support_ends_on,
                                                  )
                                                : '—'}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {runtime === null ? (
                                                <span className="text-sm text-muted-foreground">
                                                    {t(
                                                        'report.runtime.notUsed',
                                                    )}
                                                </span>
                                            ) : (
                                                <RuntimeSupportBadge
                                                    runtime={runtime}
                                                />
                                            )}
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}
