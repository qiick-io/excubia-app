import { useTranslation } from 'react-i18next';
import { KpiTile, kpiDeltaOf } from '@/components/charts/kpi-tile';
import { localizeKpiDelta } from '@/lib/kpi-delta';
import { historySparkline } from '@/components/dashboard/kpi-history';
import { useRangeTabUrl } from '@/components/reports/time-range-picker';
import { RUNTIME_ROUTES_ID } from '@/components/reports/runtime-routes-card';
import type { FormatNumber } from '@/hooks/use-number-format';
import type { RuntimeSummary } from '@/types';
import type { DashboardHistory } from '@/types/dashboard';

/** Runtime readings for the selected window with daily traffic and latency history. */
export function RuntimeKpis({
    runtime,
    slug,
    history,
    rangeLabel,
    formatCount,
    formatNumber,
    formatMs,
}: {
    runtime: RuntimeSummary;
    slug: string;
    history: DashboardHistory;
    rangeLabel: string;
    formatCount: (value: number) => string;
    formatNumber: FormatNumber;
    formatMs: (value: number | null) => string;
}) {
    const { t } = useTranslation();
    const tabUrl = useRangeTabUrl();
    const routesHref = (filters?: Record<string, string>) =>
        tabUrl(slug, 'runtime', RUNTIME_ROUTES_ID, filters);
    const requests = runtime.requests;
    const errorRate =
        requests.count > 0 ? (requests.errors / requests.count) * 100 : 0;
    const requestsDelta =
        requests.count > 0
            ? localizeKpiDelta(
                  kpiDeltaOf(
                      requests.count,
                      history.requests?.previous ?? null,
                      null,
                  ),
                  requests.count,
                  history.requests?.previous ?? null,
                  formatNumber,
              )
            : null;
    const latencyDelta =
        requests.averageMs === null
            ? null
            : localizeKpiDelta(
                  kpiDeltaOf(
                      requests.averageMs,
                      history.latency?.previous ?? null,
                      false,
                  ),
                  requests.averageMs,
                  history.latency?.previous ?? null,
                  formatNumber,
              );

    return (
        <section
            aria-label={t('charts.keyMetrics')}
            className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4"
        >
            <KpiTile
                label={t('runtime.requests')}
                href={routesHref()}
                value={formatCount(requests.count)}
                delta={requestsDelta}
                secondary={[
                    requestsDelta ? t('charts.previousRange') : rangeLabel,
                    runtime.isSampled ? t('runtime.sampled') : null,
                ]
                    .filter(Boolean)
                    .join(' · ')}
                chart={historySparkline(history.requests)}
            />
            <KpiTile
                label={t('runtime.errors')}
                href={routesHref({ server_errors: '1' })}
                value={formatCount(requests.errors)}
                secondary={t('runtime.errorRate', {
                    rate: formatNumber(errorRate, {
                        maximumFractionDigits: errorRate < 1 ? 2 : 1,
                    }),
                })}
            />
            <KpiTile
                label={t('runtime.averageResponse')}
                href={routesHref({
                    route_sort: 'average_ms',
                    route_direction: 'desc',
                })}
                value={
                    requests.averageMs === null
                        ? formatMs(null)
                        : `${formatNumber(requests.averageMs)} ms`
                }
                delta={latencyDelta}
                secondary={[
                    requests.p50 === null
                        ? null
                        : `p50 ${formatMs(requests.p50)} · p95 ${formatMs(requests.p95)} · p99 ${formatMs(requests.p99)}`,
                    latencyDelta
                        ? t('charts.previousRange')
                        : t('runtime.allRoutes'),
                ]
                    .filter(Boolean)
                    .join(' · ')}
                chart={historySparkline(history.latency)}
            />
            <KpiTile
                label={t('runtime.slowestResponse')}
                href={routesHref({
                    route_sort: 'max_ms',
                    route_direction: 'desc',
                })}
                value={formatMs(requests.maxMs)}
                secondary={t('runtime.allRoutes')}
            />
        </section>
    );
}
