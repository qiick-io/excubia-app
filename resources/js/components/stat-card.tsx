import type { FormatNumber } from '@/hooks/use-number-format';

export type StatTrend = {
    /** Change against the previous period: positive, negative or zero. */
    delta: number;
    /** Text of the badge, e.g. "+12.5%" or "+3". */
    label: string;
};

/**
 * The badge text for a change: a percentage when there is a previous value, otherwise the
 * absolute change.
 */
export function trendOf(
    value: number,
    previous: number | null,
    formatNumber: FormatNumber,
): StatTrend | null {
    if (previous === null) {
        return null;
    }

    const delta = value - previous;

    if (previous === 0) {
        return {
            delta,
            label: formatNumber(delta, { signDisplay: 'exceptZero' }),
        };
    }

    const ratio = delta / previous;
    const digits = Math.abs(ratio) < 0.1 ? 1 : 0;

    return {
        delta,
        label: formatNumber(ratio, {
            style: 'percent',
            signDisplay: ratio > 0 ? 'always' : 'auto',
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
            useGrouping: false,
        }),
    };
}
