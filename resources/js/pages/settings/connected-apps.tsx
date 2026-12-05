import { Head } from '@inertiajs/react';
import { AppWindow } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import connectedApps from '@/routes/connected-apps';

type ConnectedApp = {
    id: string;
    client: { name: string | null; redirectHosts: string[] };
};

/**
 * Account → Connected apps: review apps authorised against this account.
 * Empty until qiick/laravel-mcp-oauth lands (#589).
 */
export default function ConnectedApps({
    connectedApps: apps,
}: {
    connectedApps: ConnectedApp[];
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.connected-apps');

    return (
        <AppLayout breadcrumbs={[{ title, href: connectedApps.index() }]}>
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.connectedApps.description')}
                    />
                    {apps.length === 0 ? (
                        <PageEmptyState
                            compact
                            icon={AppWindow}
                            title={t('settings.connectedApps.emptyTitle')}
                            description={t(
                                'settings.connectedApps.emptyDescription',
                            )}
                        />
                    ) : null}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
