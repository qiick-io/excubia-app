import type { KpiDelta } from '@/components/charts/kpi-tile';
import type { FormatNumber } from '@/hooks/use-number-format';

/** Fractions below this get one decimal, so a small change does not read as "0%". */
const ONE_DECIMAL_BELOW = 0.1;

/**
 * Rewrites the label of a registry `kpiDeltaOf` result in the selected UI language
 * (#493). The registry formats the change with a fixed "1.5%" shape; direction and
 * tone stay the registry's. No React or alias value imports, so `node --test` can
 * load this file directly.
 */
export function localizeKpiDelta(
    delta: KpiDelta | null,
    value: number,
    previous: number | null,
    formatNumber: FormatNumber,
): KpiDelta | null {
    if (delta === null || previous === null) {
        return delta;
    }

    const change = value - previous;

    if (previous === 0) {
        return {
            ...delta,
            label: formatNumber(change, { signDisplay: 'exceptZero' }),
        };
    }

    const ratio = change / previous;
    const digits = Math.abs(ratio) < ONE_DECIMAL_BELOW ? 1 : 0;

    return {
        ...delta,
        label: formatNumber(ratio, {
            style: 'percent',
            signDisplay: ratio > 0 ? 'always' : 'auto',
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
            useGrouping: false,
        }),
    };
}
