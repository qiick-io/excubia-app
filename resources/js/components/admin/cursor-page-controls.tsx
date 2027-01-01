import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

export type CursorPage = {
    shown: number;
    total: number;
    previous: string | null;
    next: string | null;
};

/** Navigation for a bounded list whose URLs carry a cursor. */
export function CursorPageControls({
    page,
    label,
}: {
    page: CursorPage;
    label: string;
}) {
    const { t } = useTranslation();

    if (
        page.previous === null &&
        page.next === null &&
        page.shown >= page.total
    ) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-2" aria-label={label}>
            <span className="text-sm text-muted-foreground">
                {t('common.showingCount', {
                    shown: page.shown,
                    total: page.total,
                })}
            </span>
            {page.previous ? (
                <Button asChild size="sm" variant="outline">
                    <Link href={page.previous} preserveScroll>
                        {t('common.previousPage')}
                    </Link>
                </Button>
            ) : null}
            {page.next ? (
                <Button asChild size="sm" variant="outline">
                    <Link href={page.next} preserveScroll>
                        {t('common.nextPage')}
                    </Link>
                </Button>
            ) : null}
        </nav>
    );
}
