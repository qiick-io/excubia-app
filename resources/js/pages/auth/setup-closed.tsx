import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { SetupClosed } from '@/components/auth/setup-closed';
import AuthLayout from '@/layouts/auth-layout';
import { login } from '@/routes';

/**
 * Directs visitors to sign in once the first-run wizard has closed. Uses the
 * shared `@qiick/setup-closed` content inside the simple auth layout.
 */
export default function SetupClosedPage() {
    const { t } = useTranslation();
    const title = t('setupClosed.title');

    return (
        <AuthLayout
            title={title}
            description={t('auth.setup.closedDescription')}
        >
            <Head title={title} />
            <SetupClosed signInHref={login.url()} />
        </AuthLayout>
    );
}
