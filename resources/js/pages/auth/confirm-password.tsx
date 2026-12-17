import { Head, Link, router } from '@inertiajs/react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { StepUpForm } from '@/components/step-up-dialog';
import AuthLayout from '@/layouts/auth-layout';
import { identityTransport } from '@/lib/identity-confirmation';
import { finish, recoverPasskey } from '@/routes/identity-confirmation';
import { dashboard } from '@/routes';
import { request as requestPasswordReset } from '@/routes/password';

/** Renders the shared confirmation form for direct access to a protected page. */
export default function ConfirmIdentityPage({
    canRecoverAccount = false,
}: {
    canRecoverAccount?: boolean;
}) {
    const { t } = useTranslation();
    const transport = useMemo(() => identityTransport('recent'), []);

    return (
        <AuthLayout
            title={t('stepUp.title')}
            description={t('stepUp.continueDescription')}
        >
            <Head title={t('stepUp.title')} />
            <StepUpForm
                transport={transport}
                recoveryHref={recoverPasskey.url()}
                onCancel={() => router.visit(dashboard.url())}
                onConfirmed={() => router.visit(finish.url())}
            />
            <Link href={recoverPasskey.url()} className="text-sm underline">
                {t('stepUp.replacePasskey')}
            </Link>
            {canRecoverAccount ? (
                <Link
                    href={requestPasswordReset.url()}
                    className="text-sm underline"
                >
                    {t('auth.login.forgotPassword')}
                </Link>
            ) : null}
        </AuthLayout>
    );
}
