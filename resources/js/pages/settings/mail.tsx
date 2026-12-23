import { Head } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import Heading from '@/components/heading';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import mailSettings from '@/routes/mail-settings';
import { edit as editProfile } from '@/routes/profile';

/**
 * Instance → Mail: SMTP and sender come from the install `.env` today.
 * Empty-state until a settings form ships; still shows the configured from address.
 */
export default function MailSettingsPage({
    mailer,
    fromAddress,
    fromName,
}: {
    mailer: string;
    fromAddress: string;
    fromName: string;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.mail');

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settingsNavigation.title'), href: editProfile() },
                { title, href: mailSettings.edit() },
            ]}
        >
            <SettingsLayout>
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.mail.description')}
                    />
                    <PageEmptyState
                        compact
                        icon={Mail}
                        title={t('settings.mail.emptyTitle')}
                        description={t('settings.mail.emptyDescription', {
                            mailer,
                            from:
                                fromName && fromAddress
                                    ? `${fromName} <${fromAddress}>`
                                    : fromAddress || t('settings.mail.notSet'),
                        })}
                    />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
