import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { formatNumber } from '@/lib/format';

export type FormatNumber = (
    value: number,
    options?: Intl.NumberFormatOptions,
) => string;

/** Formats numeric telemetry with the selected UI language. */
export function useNumberFormat(): FormatNumber {
    const { i18n } = useTranslation();
    const locale = i18n.resolvedLanguage ?? i18n.language;

    return useMemo(
        () => (value: number, options?: Intl.NumberFormatOptions) =>
            formatNumber(value, options, locale),
        [locale],
    );
}
