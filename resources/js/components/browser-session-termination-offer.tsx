import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { revokeOtherBrowserSessions } from '@/routes/security';

/** Offers to sign out other browsers after a successful factor change. */
export default function BrowserSessionTerminationOffer() {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(true);
    const termination = useForm({});

    return (
        <ConfirmDestructiveDialog
            open={isOpen}
            onOpenChange={setIsOpen}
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
