import type { ColumnDef } from '@tanstack/react-table';
import { Head, Link, useForm } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { EmptyStatus } from '@/components/empty-status';
import Heading from '@/components/heading';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { useDateFormat } from '@/lib/date-format';
import { normalizePaginated } from '@/lib/pagination';
import type { LaravelPaginated } from '@/lib/pagination';
import sessions from '@/routes/browser-sessions';
import { edit as editProfile } from '@/routes/profile';
import type { Paginated } from '@/types';

type BrowserSessionRow = {
    public_id: string;
    is_current: boolean;
    ip_address: string | null;
    device: string | null;
    signed_in_at: string;
    last_activity_at: string;
};

type Props = {
    browserSessions:
        | LaravelPaginated<BrowserSessionRow>
        | Paginated<BrowserSessionRow>;
    isRecentlyConfirmed: boolean;
    canConfirmLocally: boolean;
    canConfirmWithSso: boolean;
    errors: { sso?: string };
};

/** Settings view of active browser sign-ins and recently verified termination controls. */
export default function BrowserSessions({
    browserSessions,
    isRecentlyConfirmed,
    canConfirmLocally,
    canConfirmWithSso,
    errors,
}: Props) {
    const { t } = useTranslation();
    const { dateTime } = useDateFormat();
    const pagination = normalizePaginated(browserSessions);
    const [terminationTarget, setTerminationTarget] = useState<
        BrowserSessionRow | 'all' | null
    >(null);
    const termination = useForm({});
    const isTerminatingAll = terminationTarget === 'all';
    const title = t('settingsNavigation.items.sessions');

    const columns: ColumnDef<BrowserSessionRow>[] = [
        {
            id: 'device',
            header: t('settings.browserSessions.browser'),
            cell: ({ row }) => (
                <div className="flex items-center gap-2 whitespace-nowrap">
                    <span>
                        {row.original.device ??
                            t('settings.browserSessions.unknownDevice')}
                    </span>
                    {row.original.is_current && (
                        <Badge variant="secondary">
                            {t('settings.browserSessions.current')}
                        </Badge>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'ip_address',
            header: t('settings.browserSessions.ipAddress'),
        },
        {
            accessorKey: 'signed_in_at',
            header: t('settings.browserSessions.signedIn'),
            cell: ({ row }) => (
                <time dateTime={row.original.signed_in_at}>
                    {dateTime(row.original.signed_in_at)}
                </time>
            ),
        },
        {
            accessorKey: 'last_activity_at',
            header: t('settings.browserSessions.lastActive'),
            cell: ({ row }) => (
                <time dateTime={row.original.last_activity_at}>
                    {dateTime(row.original.last_activity_at)}
                </time>
            ),
        },
        ...(isRecentlyConfirmed
            ? [
                  {
                      id: 'actions',
                      header: t('settings.browserSessions.actions'),
                      meta: {
                          headerClassName: 'w-[1%] text-right',
                          cellClassName: 'text-right',
                      },
                      cell: ({ row }) => (
                          <DataTableRowActions
                              label={t('settings.browserSessions.actions')}
                          >
                              <HeaderIconButton
                                  type="button"
                                  size="icon-sm"
                                  label={t('settings.browserSessions.signOut')}
                                  onClick={() =>
                                      setTerminationTarget(row.original)
                                  }
                              >
                                  <LogOut className="size-3.5" />
                              </HeaderIconButton>
                          </DataTableRowActions>
                      ),
                  } satisfies ColumnDef<BrowserSessionRow>,
              ]
            : []),
    ];

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: sessions.index() },
            ]}
        >
            <Head title={title} />
            <SettingsLayout wide>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.browserSessions.description')}
                    />
                    {errors.sso && (
                        <Alert variant="destructive">
                            <AlertDescription>{errors.sso}</AlertDescription>
                        </Alert>
                    )}
                    {!isRecentlyConfirmed && (
                        <div className="space-y-2">
                            <p className="text-sm text-muted-foreground">
                                {t('settings.browserSessions.confirmHint')}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                {canConfirmLocally && (
                                    <Button variant="outline" asChild>
                                        <Link href={sessions.confirm()}>
                                            {t(
                                                'settings.browserSessions.confirm',
                                            )}
                                        </Link>
                                    </Button>
                                )}
                                {canConfirmWithSso && (
                                    <Button variant="outline" asChild>
                                        <a href={sessions.confirmSso.url()}>
                                            {t(
                                                'settings.browserSessions.confirmSso',
                                            )}
                                        </a>
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}
                    {pagination.total > 0 ? (
                        <DataTable
                            columns={columns}
                            data={pagination.data}
                            getRowId={(row) => row.public_id}
                            pagination={pagination}
                            columnPinning={{
                                left: ['device'],
                                right: isRecentlyConfirmed ? ['actions'] : [],
                            }}
                        />
                    ) : (
                        <EmptyStatus>
                            {t('settings.browserSessions.empty')}
                        </EmptyStatus>
                    )}
                    {isRecentlyConfirmed && pagination.total > 0 && (
                        <Button
                            type="button"
                            variant="destructive-outline"
                            onClick={() => setTerminationTarget('all')}
                        >
                            <LogOut />
                            {t('settings.browserSessions.signOutAll')}
                        </Button>
                    )}
                </div>
                <ConfirmDestructiveDialog
                    open={terminationTarget !== null}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setTerminationTarget(null);
                        }
                    }}
                    title={t(
                        isTerminatingAll
                            ? 'settings.browserSessions.signOutAllTitle'
                            : 'settings.browserSessions.signOutTitle',
                    )}
                    description={t(
                        isTerminatingAll || terminationTarget?.is_current
                            ? 'settings.browserSessions.includesCurrent'
                            : 'settings.browserSessions.otherDescription',
                    )}
                    confirmLabel={t(
                        isTerminatingAll
                            ? 'settings.browserSessions.signOutAll'
                            : 'settings.browserSessions.signOut',
                    )}
                    confirming={termination.processing}
                    onConfirm={() => {
                        if (terminationTarget === null) {
                            return;
                        }

                        termination.submit(
                            sessions.destroy(
                                terminationTarget === 'all'
                                    ? undefined
                                    : terminationTarget.public_id,
                            ),
                            {
                                preserveScroll: true,
                                onSuccess: () => setTerminationTarget(null),
                            },
                        );
                    }}
                />
            </SettingsLayout>
        </AppLayout>
    );
}
