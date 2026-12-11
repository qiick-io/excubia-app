import { useTranslation } from 'react-i18next';
import { KpiTile } from '@/components/charts/kpi-tile';
import type { AiUsageTotals } from '@/types';

/** The AI usage totals link to the by-model table for the active time range. */
export function AiUsageKpis({
    totals,
    isSampled,
    modelsHref,
    rangeLabel,
    count,
    money,
    ms,
}: {
    totals: AiUsageTotals;
    isSampled: boolean;
    modelsHref: string;
    rangeLabel: string;
    count: (value: number) => string;
    money: (value: number | null) => string;
    ms: (value: number | null) => string;
}) {
    const { t } = useTranslation();

    return (
        <section
            aria-label={t('charts.keyMetrics')}
            className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4"
        >
            <KpiTile
                label={t('ai.spend')}
                value={money(totals.cost ?? 0)}
                href={modelsHref}
                secondary={`${rangeLabel} · ${totals.hasUnpriced ? t('ai.unpricedHint') : t('ai.estimate')}`}
            />
            <KpiTile
                label={t('ai.calls')}
                value={count(totals.count)}
                href={modelsHref}
                secondary={[
                    t('ai.errorRate', {
                        rate: (totals.errorRate ?? 0).toFixed(
                            (totals.errorRate ?? 0) < 1 ? 2 : 1,
                        ),
                    }),
                    isSampled ? t('runtime.sampled') : null,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            />
            <KpiTile
                label={t('ai.failovers')}
                value={count(totals.failovers)}
                secondary={t('ai.failoversHint')}
            />
            <KpiTile
                label={t('ai.p95')}
                value={ms(totals.p95)}
                href={modelsHref}
                secondary={[
                    t('ai.allCalls'),
                    totals.p50 === null
                        ? null
                        : `p50 ${ms(totals.p50)} · p99 ${ms(totals.p99)}`,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            />
        </section>
    );
}
