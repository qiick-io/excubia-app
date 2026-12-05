import { Head, Link } from '@inertiajs/react';
import { ArrowUpRight, Coins } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import { AI_GUIDE_URL } from '@/components/reports/ai-usage-view';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import aiPricesRoutes from '@/routes/ai-prices';
import aiSettings from '@/routes/ai-settings';
import type { BreadcrumbItem } from '@/types';
import { edit as editProfile } from '@/routes/profile';

/**
 * AI → Models: provider and model from `.env`, plus the prices section (#331).
 * Tool checkboxes live on AI → Tools.
 */
export default function AiModelsSettingsPage({
    canManageTools,
    canManagePrices,
    hasAiUsage,
    isEnabled,
    isWriteEnabled,
    isMcpWriteEnabled,
    provider,
    model,
}: {
    canManageTools: boolean;
    canManagePrices: boolean;
    hasAiUsage: boolean;
    isEnabled: boolean;
    isWriteEnabled: boolean;
    isMcpWriteEnabled: boolean;
    provider: string;
    model: string;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.models');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        { title, href: aiSettings.edit.url() },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <SettingsLayout>
                <Heading variant="small" title={title} />
                {canManageTools ? (
                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.ai.title')}
                            description={t('settings.ai.description')}
                        />

                        <div className="rounded-md border border-border p-4 text-sm">
                            <p>
                                {t('settings.ai.statusLabel')}:{' '}
                                <span className="font-medium">
                                    {isEnabled
                                        ? t('settings.ai.statusOn')
                                        : t('settings.ai.statusOff')}
                                </span>
                            </p>
                            <p className="mt-2">
                                {t('settings.ai.writesLabel')}:{' '}
                                <span className="font-medium">
                                    {isWriteEnabled
                                        ? t('settings.ai.writesOn')
                                        : t('settings.ai.writesOff')}
                                </span>
                                {isWriteEnabled && !isMcpWriteEnabled ? (
                                    <span className="text-muted-foreground">
                                        {' · '}
                                        {t('settings.ai.mcpWritesOff')}
                                    </span>
                                ) : null}
                            </p>
                            <p className="mt-2">
                                {t('settings.ai.providerLabel')}:{' '}
                                <span className="font-mono text-xs">
                                    {provider}
                                </span>
                                {' · '}
                                {t('settings.ai.modelLabel')}:{' '}
                                <span className="font-mono text-xs">
                                    {model || '—'}
                                </span>
                            </p>
                            <p className="mt-2 text-muted-foreground">
                                {t('settings.ai.envHint')}
                            </p>
                        </div>
                    </div>
                ) : null}

                {canManagePrices ? (
                    <section
                        className="space-y-6"
                        data-test="ai-prices-section"
                    >
                        <Heading
                            variant="small"
                            title={t('settings.ai.pricesTitle')}
                            description={t('settings.ai.pricesDescription')}
                        />

                        {hasAiUsage ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button variant="outline" asChild>
                                    <Link href={aiPricesRoutes.edit.url()}>
                                        {t('settings.ai.pricesEdit')}
                                    </Link>
                                </Button>
                                <Button
                                    variant="link"
                                    asChild
                                    className="text-muted-foreground"
                                >
                                    <a
                                        href={AI_GUIDE_URL}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        {t('settings.ai.pricesDocs')}
                                        <ArrowUpRight className="size-3.5" />
                                    </a>
                                </Button>
                            </div>
                        ) : (
                            <PageEmptyState
                                compact
                                icon={Coins}
                                title={t('settings.ai.pricesEmptyTitle')}
                                description={t(
                                    'settings.ai.pricesEmptyDescription',
                                )}
                                action={
                                    <Button variant="outline" asChild>
                                        <Link href={aiPricesRoutes.edit.url()}>
                                            {t('settings.ai.pricesOpenAnyway')}
                                        </Link>
                                    </Button>
                                }
                                docsHref={AI_GUIDE_URL}
                                docsLabel={t('settings.ai.pricesDocs')}
                            />
                        )}
                    </section>
                ) : null}
            </SettingsLayout>
        </AppLayout>
    );
}
