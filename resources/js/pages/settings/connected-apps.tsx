import { Head, router } from '@inertiajs/react';
import { AppWindow } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import connectedApps from '@/routes/connected-apps';

type ConnectedApp = {
    id: string;
    client: { name: string | null; redirectHosts: string[] };
};

/**
 * Account → Connected apps: review apps authorised against this account.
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
                    ) : (
                        <ul className="divide-y">
                            {apps.map((app) => (
                                <li
                                    key={app.id}
                                    className="flex items-center justify-between gap-3 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium break-words">
                                            {app.client.name ??
                                                t(
                                                    'oauth.authorize.unknownClient',
                                                )}
                                        </p>
                                        <p className="text-sm break-words text-muted-foreground">
                                            {app.client.redirectHosts.join(
                                                ', ',
                                            )}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            router.delete(
                                                connectedApps.destroy.url(
                                                    app.id,
                                                ),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t('oauth.authorize.revoke')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
