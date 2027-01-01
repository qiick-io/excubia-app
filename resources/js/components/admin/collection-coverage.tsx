import { useTranslation } from 'react-i18next';

export type CollectionCoverageData = { shown: number; total: number };

/** Explains a truncated preview only when the collection exceeds its display limit. */
export function CollectionCoverage({
    shown,
    total,
    label,
}: CollectionCoverageData & { label?: string }) {
    const { t } = useTranslation();

    return shown < total ? (
        <p className="text-sm text-muted-foreground">
            {label ? `${label} · ` : ''}
            {t('common.showingCount', { shown, total })}
        </p>
    ) : null;
}
