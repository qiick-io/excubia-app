import { useTranslation } from 'react-i18next';
import { KpiTile, kpiDeltaOf } from '@/components/charts/kpi-tile';
import { localizeKpiDelta } from '@/lib/kpi-delta';
import {
    historySparkline,
    KpiRatio,
    OpenExceptionsKpi,
} from '@/components/dashboard/kpi-history';
import { ReportCompositions } from '@/components/dashboard/report-compositions';
import {
    RUNTIMES,
    runtimeLabel,
    supportStatus,
} from '@/components/reports/runtime-support';
import { useNumberFormat } from '@/hooks/use-number-format';
import { cn } from '@/lib/utils';
import { useRangeTabUrl } from '@/components/reports/time-range-picker';
import projectsRoutes from '@/routes/projects';
import type { HealthReportSummary } from '@/types';
import type { DashboardHistory, RuntimeOverview } from '@/types/dashboard';

/** The project Board, with its current readings above their two compositions. */
export function OverviewBoard({
    slug,
    openFindings,
    latest,
    history,
    hasExceptions,
    runtime,
}: {
    slug: string;
    openFindings: number;
    latest: HealthReportSummary;
    history: DashboardHistory;
    hasExceptions: boolean;
    runtime: RuntimeOverview | null;
}) {
    const { t } = useTranslation();
    const formatNumber = useNumberFormat();
    const tabUrl = useRangeTabUrl();
    const counts = latest.counts;
    const checks = latest.checks;
    const checksTotal =
        checks.pass + checks.warn + checks.fail + checks.skipped;
    const runtimes = RUNTIMES.flatMap((name) => {
        const version = latest.runtime?.[name];

        return version ? [{ name, version }] : [];
    });
    const unsupported = runtimes.find(
        ({ version }) =>
            supportStatus(version.security_support_ends_on) !== 'supported',
    );
    const supported = runtimes.filter(
        ({ version }) =>
            supportStatus(version.security_support_ends_on) === 'supported',
    ).length;
    const requestCount = runtime?.requests.count ?? 0;
    const errors = runtime?.requests.errors ?? 0;
    const errorRate = requestCount > 0 ? (errors / requestCount) * 100 : 0;
    const averageMs = runtime?.requests.averageMs;
    const compareSnapshot = t('charts.previousSnapshot', { count: 30 });
    const compareRange = t('charts.previousRange');
    const checksDelta = localizeKpiDelta(
        kpiDeltaOf(checks.pass, history.checks?.previous ?? null, true),
        checks.pass,
        history.checks?.previous ?? null,
        formatNumber,
    );
    const exceptions = history.exceptions;
    const requestDelta =
        requestCount > 0
            ? localizeKpiDelta(
                  kpiDeltaOf(
                      requestCount,
                      history.requests?.previous ?? null,
                      null,
                  ),
                  requestCount,
                  history.requests?.previous ?? null,
                  formatNumber,
              )
            : null;

    return (
        <>
            <section
                aria-label={t('charts.keyMetrics')}
                className={cn(
                    // An odd last tile spans the two-column row (app-ui docs/charts.md).
                    'grid grid-cols-1 gap-4 sm:grid-cols-2 sm:*:last:odd:col-span-2 xl:*:last:odd:col-span-1',
                    hasExceptions && runtime !== null
                        ? 'xl:grid-cols-5'
                        : hasExceptions || runtime !== null
                          ? 'xl:grid-cols-4'
                          : 'xl:grid-cols-3',
                )}
            >
                <KpiTile
                    label={t('report.overview.findings')}
                    value={formatNumber(openFindings)}
                    href={projectsRoutes.view.url(
                        { project: slug, view: 'findings' },
                        { query: { status: 'open' } },
                    )}
                />
                <KpiTile
                    label={t('report.overview.checks')}
                    href={
                        projectsRoutes.show.url(slug, {
                            mergeQuery: { checks: 'pass' },
                        }) + '#report-checks'
                    }
                    value={<KpiRatio value={checks.pass} total={checksTotal} />}
                    delta={checksDelta}
                    secondary={checksDelta ? compareSnapshot : undefined}
                    chart={historySparkline(history.checks)}
                />
                <KpiTile
                    label={t('report.overview.runtimes')}
                    href={
                        runtimes.length === 0
                            ? undefined
                            : projectsRoutes.show.url(slug, {
                                  mergeQuery: { support: 'supported' },
                              }) + '#report-runtimes'
                    }
                    value={
                        runtimes.length === 0 ? (
                            '—'
                        ) : (
                            <KpiRatio
                                value={supported}
                                total={runtimes.length}
                            />
                        )
                    }
                    secondary={
                        runtimes.length === 0
                            ? t('report.overview.runtimesUnavailable')
                            : unsupported
                              ? t('report.overview.runtimeStatus', {
                                    runtime: runtimeLabel(
                                        unsupported.name,
                                        unsupported.version,
                                        t,
                                    ),
                                    status: t(
                                        `report.support.${supportStatus(unsupported.version.security_support_ends_on)}`,
                                    ).toLowerCase(),
                                })
                              : runtimes
                                    .map(({ name, version }) =>
                                        runtimeLabel(name, version, t),
                                    )
                                    .join(', ')
                    }
                />
                {hasExceptions && exceptions ? (
                    <OpenExceptionsKpi history={exceptions} slug={slug} />
                ) : null}
                {runtime ? (
                    <KpiTile
                        label={
                            runtime.range === 'custom'
                                ? t('runtime.requests')
                                : t('report.overview.requests', {
                                      count: runtime.hours,
                                  })
                        }
                        value={formatNumber(requestCount)}
                        href={tabUrl(slug, 'runtime', 'runtime-routes')}
                        delta={requestDelta}
                        secondary={[
                            t('dashboard.telemetry.errors', {
                                count: errors,
                                rate: formatNumber(errorRate, {
                                    maximumFractionDigits:
                                        errorRate < 1 ? 2 : 1,
                                }),
                            }),
                            averageMs != null
                                ? t('report.overview.averageMs', {
                                      ms: formatNumber(averageMs),
                                  })
                                : null,
                            requestDelta ? compareRange : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                        chart={historySparkline(history.requests)}
                    />
                ) : null}
            </section>
            <ReportCompositions findings={counts} checks={checks} />
        </>
    );
}
