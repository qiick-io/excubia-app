import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { getQueryParam } from '@/lib/admin-query-params';
import { cn } from '@/lib/utils';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import {
    CHECK_STATUS_VARIANTS,
    checkLabel,
} from '@/components/reports/check-details';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { ReportHealth } from '@/types';

/** Statuses that need a look: the overview lists only these checks by default (#292). */
const PROBLEM_STATUSES = new Set(['fail', 'warn']);

/**
 * The checks of the latest report that did not pass, by group (infrastructure, configuration,
 * dependencies, then ids this app does not know), their status and how many findings they
 * raised. "All checks" shows every check; with nothing failing, one line says they all pass.
 * The card is as tall as its list, with no inner scroll (#335): a list that scrolled inside a
 * card stretched to its neighbours' height showed about 15 rows and left a short list padded
 * with empty space.
 */
export function ChecksCard({
    health,
    className,
}: {
    health: ReportHealth;
    className?: string;
}) {
    const { t } = useTranslation();
    const visit = useFilterBarVisit();
    const [search, setSearch] = useState('');
    const checks = getQueryParam(usePage().url, 'checks');
    const status = checks === 'pass' || checks === 'all' ? checks : 'problems';
    const searchTerm = search.trim().toLowerCase();
    const clearFilters = () => {
        setSearch('');
        visit({ checks: null });
    };

    const groups = health.groups
        .map((group) => ({
            ...group,
            checks: group.checks.filter((check) => {
                const matchesStatus =
                    status === 'all' ||
                    (status === 'pass'
                        ? check.status === 'pass'
                        : PROBLEM_STATUSES.has(check.status));
                const label = checkLabel(t, check.checkId, check.name);

                return (
                    matchesStatus &&
                    `${label} ${check.checkId}`
                        .toLowerCase()
                        .includes(searchTerm)
                );
            }),
        }))
        .filter((group) => group.checks.length > 0);
    // Skipped checks did not run: "All N checks pass" counts the ones that did.
    const ranCount = health.groups
        .flatMap((group) => group.checks)
        .filter((check) => check.status !== 'skipped').length;

    return (
        <Card
            id="report-checks"
            className={cn('flex scroll-mt-4 flex-col', className)}
        >
            <CardHeader className="pb-3">
                <CardTitle>{t('report.checks')}</CardTitle>
            </CardHeader>
            <CardContent className="flex min-h-0 flex-1 flex-col gap-3">
                <FilterBar
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder={t('common.search')}
                    filters={[
                        {
                            key: 'checks',
                            type: 'select',
                            label: t('report.runtime.status'),
                            defaultValue: 'problems',
                            options: [
                                {
                                    value: 'problems',
                                    label: t(
                                        'report.overview.checksFailingOnly',
                                    ),
                                },
                                {
                                    value: 'pass',
                                    label: t('report.status.pass'),
                                },
                                {
                                    value: 'all',
                                    label: t('report.overview.allChecks'),
                                },
                            ],
                        },
                    ]}
                    values={{ checks: status }}
                    onValuesChange={(values) =>
                        visit({
                            checks:
                                typeof values.checks === 'string' &&
                                values.checks !== 'problems'
                                    ? values.checks
                                    : null,
                        })
                    }
                    onClearAll={clearFilters}
                />
                {groups.length === 0 ? (
                    status === 'problems' && searchTerm === '' ? (
                        <p className="text-sm text-muted-foreground">
                            {t('report.overview.allChecksPassCount', {
                                count: ranCount,
                            })}
                        </p>
                    ) : (
                        <FilterBarNoResults onClearAll={clearFilters} />
                    )
                ) : (
                    <CardTableScroll
                        label={t('report.checks')}
                        className="max-h-96 xl:max-h-none xl:flex-1"
                    >
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('report.check')}</TableHead>
                                    <TableHead>
                                        {t('report.runtime.status')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('report.findings')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            {groups.map((group) => (
                                <TableBody key={group.category}>
                                    <TableRow className="bg-muted/50 hover:bg-muted/50">
                                        <TableHead
                                            scope="colgroup"
                                            colSpan={2}
                                            className="font-medium text-foreground"
                                        >
                                            {t(
                                                `checks.category.${group.category}`,
                                            )}
                                        </TableHead>
                                        <TableCell className="text-right">
                                            <Badge
                                                variant={
                                                    CHECK_STATUS_VARIANTS[
                                                        status === 'pass'
                                                            ? 'pass'
                                                            : group.status
                                                    ]
                                                }
                                            >
                                                {t(
                                                    `report.status.${status === 'pass' ? 'pass' : group.status}`,
                                                )}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                    {group.checks.map((check) => (
                                        <TableRow key={check.checkId}>
                                            <TableCell>
                                                <div className="font-medium">
                                                    {checkLabel(
                                                        t,
                                                        check.checkId,
                                                        check.name,
                                                    )}
                                                </div>
                                                <div className="font-mono text-xs text-muted-foreground">
                                                    {check.checkId}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        CHECK_STATUS_VARIANTS[
                                                            check.status
                                                        ]
                                                    }
                                                >
                                                    {t(
                                                        `report.status.${check.status}`,
                                                    )}
                                                </Badge>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {check.issues}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            ))}
                        </Table>
                    </CardTableScroll>
                )}
            </CardContent>
        </Card>
    );
}
