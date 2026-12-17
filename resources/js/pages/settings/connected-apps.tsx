import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppWindow } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { McpOAuthAdminGrants } from '@/components/mcp-oauth/mcp-oauth-admin-grants';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from '@/lib/connected-apps-tab';
import { mcpOAuthRequest } from '@/lib/mcp-oauth-requests';
import { cn } from '@/lib/utils';
import connectedApps from '@/routes/connected-apps';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

type ConnectedApp = {
    id: string;
    client: { name: string | null; redirectHosts: string[] };
    revokedAt?: string | null;
    revocationReason?: string | null;
};

type ConnectedAppsProps = {
    connectedApps: ConnectedApp[];
    pendingRevocations: string[];
    revokedApps: ConnectedApp[];
    adminOrganisation: string | null;
};

/** Account settings for personal app connections and organisation grant oversight. */
export default function ConnectedApps({
    connectedApps: apps,
    pendingRevocations,
    revokedApps,
    adminOrganisation,
}: ConnectedAppsProps) {
    const { t } = useTranslation();
    const { url } = usePage();
    const title = t('settingsNavigation.items.connected-apps');
    const activeTab = connectedAppsTabFromUrl(url);
    const personalTabHref = connectedApps.index.url();
    const adminTabHref = `${connectedApps.index.url()}?tab=admin`;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settingsNavigation.title'), href: editProfile() },
        { title, href: connectedApps.index.url() },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <SettingsLayout wide={adminOrganisation !== null}>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.connectedApps.description')}
                    />
                    {adminOrganisation ? (
                        <Tabs
                            value={activeTab}
                            activationMode="manual"
                            className="overflow-x-auto"
                        >
                            <TabsList
                                aria-label={t(
                                    'settings.connectedApps.tabsLabel',
                                )}
                                data-test="connected-apps-tabs"
                            >
                                <TabsTrigger
                                    value="personal"
                                    asChild
                                    aria-controls="connected-apps-panel-personal"
                                >
                                    <Link
                                        href={personalTabHref}
                                        preserveScroll
                                        preserveState
                                        data-test="connected-apps-tab-personal"
                                        onKeyDown={activateLinkedTabOnSpace}
                                    >
                                        {t(
                                            'settings.connectedApps.personalTab',
                                        )}
                                    </Link>
                                </TabsTrigger>
                                <TabsTrigger
                                    value="admin"
                                    asChild
                                    aria-controls="connected-apps-panel-admin"
                                >
                                    <Link
                                        href={adminTabHref}
                                        preserveScroll
                                        preserveState
                                        data-test="connected-apps-tab-admin"
                                        onKeyDown={activateLinkedTabOnSpace}
                                    >
                                        {t('settings.connectedApps.adminTab')}
                                    </Link>
                                </TabsTrigger>
                            </TabsList>
                            <TabsContent
                                value="personal"
                                id="connected-apps-panel-personal"
                                className="mt-6"
                            >
                                <PersonalApps
                                    apps={apps}
                                    pendingRevocations={pendingRevocations}
                                    revokedApps={revokedApps}
                                />
                            </TabsContent>
                            <TabsContent
                                value="admin"
                                id="connected-apps-panel-admin"
                                className="mt-6"
                            >
                                <McpOAuthAdminGrants
                                    organisation={adminOrganisation}
                                />
                            </TabsContent>
                        </Tabs>
                    ) : (
                        <PersonalApps
                            apps={apps}
                            pendingRevocations={pendingRevocations}
                            revokedApps={revokedApps}
                        />
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}

function PersonalApps({
    apps,
    pendingRevocations,
    revokedApps,
}: {
    apps: ConnectedApp[];
    pendingRevocations: string[];
    revokedApps: ConnectedApp[];
}) {
    const { t } = useTranslation();
    const [target, setTarget] = useState<ConnectedApp>();
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [hasError, setHasError] = useState(false);
    const [localPending, setLocalPending] = useState<string>();
    const pending = new Set([
        ...pendingRevocations,
        ...(localPending ? [localPending] : []),
    ]);
    const hasPending = apps.some((app) => pending.has(app.id));

    function refresh() {
        router.reload({
            only: ['connectedApps', 'pendingRevocations', 'revokedApps'],
            onSuccess: () => setLocalPending(undefined),
        });
    }

    async function revoke(app: ConnectedApp) {
        setIsSubmitting(true);
        setHasError(false);
        try {
            const response = await mcpOAuthRequest(
                connectedApps.destroy.url(app.id),
                {
                    method: 'DELETE',
                },
            );
            if (response.status === 409) {
                setLocalPending(app.id);
            } else if (response.ok || response.status === 404) {
                refresh();
            } else {
                setHasError(true);
            }
        } catch {
            setHasError(true);
        } finally {
            setTarget(undefined);
            setIsSubmitting(false);
        }
    }

    return (
        <div
            className="max-w-xl space-y-4"
            id="connected-apps-list"
            tabIndex={-1}
        >
            {(hasPending || hasError) && (
                <Alert>
                    <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                        {hasPending && (
                            <p>
                                {t(
                                    localPending
                                        ? 'settings.connectedApps.pendingDescription'
                                        : 'settings.connectedApps.pendingRefresh',
                                )}
                            </p>
                        )}
                        {hasError && (
                            <p>{t('settings.connectedApps.revokeError')}</p>
                        )}
                        <Button
                            variant="outline"
                            type="button"
                            onClick={refresh}
                        >
                            {t('settings.connectedApps.refresh')}
                        </Button>
                    </AlertDescription>
                </Alert>
            )}
            {apps.length === 0 && revokedApps.length === 0 ? (
                <PageEmptyState
                    compact
                    icon={AppWindow}
                    title={t('settings.connectedApps.emptyTitle')}
                    description={t('settings.connectedApps.emptyDescription')}
                />
            ) : (
                <ul className="divide-y">
                    {[...apps, ...revokedApps].map((app) => (
                        <li
                            key={app.id}
                            className={cn(
                                'flex flex-wrap items-center justify-between gap-3 py-3',
                                app.revokedAt && 'text-muted-foreground',
                            )}
                        >
                            <div className="min-w-0">
                                <p className="font-medium break-words">
                                    {app.client.name ??
                                        t(
                                            'settings.connectedApps.unknownClient',
                                        )}
                                </p>
                                <p className="text-sm break-words text-muted-foreground">
                                    {app.client.redirectHosts.join(', ')}
                                </p>
                                {app.revokedAt && (
                                    <p className="text-sm">
                                        {t(
                                            `settings.connectedApps.reasons.${app.revocationReason ?? 'unknown'}`,
                                        )}
                                    </p>
                                )}
                            </div>
                            {app.revokedAt ? (
                                <Badge variant="secondary">
                                    {t('settings.connectedApps.revoked')}
                                </Badge>
                            ) : pending.has(app.id) ? (
                                <Badge variant="outline">
                                    {t('settings.connectedApps.pending')}
                                </Badge>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setTarget(app)}
                                >
                                    {t('settings.connectedApps.revoke')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            <ConfirmDestructiveDialog
                open={target !== undefined}
                confirming={isSubmitting}
                title={t('settings.connectedApps.confirmRevokeTitle')}
                description={t('settings.connectedApps.confirmRevoke', {
                    name:
                        target?.client.name ??
                        t('settings.connectedApps.unknownClient'),
                })}
                confirmLabel={t('settings.connectedApps.revoke')}
                returnFocusTargetSelector="#connected-apps-list"
                onOpenChange={(open) => {
                    if (!open) setTarget(undefined);
                }}
                onConfirm={() => {
                    if (target) void revoke(target);
                }}
            />
        </div>
    );
}
