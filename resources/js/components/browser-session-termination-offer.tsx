import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import {
    dismissBrowserSessionTerminationOffer,
    revokeOtherBrowserSessions,
} from '@/routes/security';

/** Offers to sign out other browsers after a successful factor change. */
export default function BrowserSessionTerminationOffer() {
    const { t } = useTranslation();
    const termination = useForm({});

    return (
        <ConfirmDestructiveDialog
            open
            onOpenChange={(isOpen) => {
                if (!isOpen && !termination.processing) {
                    termination.submit(
                        dismissBrowserSessionTerminationOffer(),
                        { preserveScroll: true },
                    );
                }
            }}
            title={t('settings.security.terminateOtherSessionsTitle')}
            description={t(
                'settings.security.terminateOtherSessionsDescription',
            )}
            cancelLabel={t('settings.security.keepOtherSessions')}
            confirmLabel={t('settings.security.terminateOtherSessions')}
            confirming={termination.processing}
            onConfirm={() => {
                termination.submit(revokeOtherBrowserSessions(), {
                    preserveScroll: true,
                });
            }}
        />
    );
}
