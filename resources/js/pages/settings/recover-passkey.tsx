import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { registerPasskey } from '@/lib/register-passkey';
import { edit } from '@/routes/security';

/** Lets a signed-in account holder enroll one replacement credential using a saved code. */
export default function RecoverPasskey() {
    const { t } = useTranslation();
    const [name, setName] = useState('');
    const [isRegistering, setIsRegistering] = useState(false);
    const [hasError, setHasError] = useState(false);

    async function replacePasskey() {
        setIsRegistering(true);
        setHasError(false);
        try {
            await registerPasskey(name, true);
            router.visit(edit.url());
        } catch (error) {
            setHasError(
                !(error instanceof DOMException && error.name === 'AbortError'),
            );
        } finally {
            setIsRegistering(false);
        }
    }

    return (
        <AuthLayout
            title={t('stepUp.replacePasskey')}
            description={t('stepUp.replacePasskeyDescription')}
        >
            <Head title={t('stepUp.replacePasskey')} />
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    void replacePasskey();
                }}
            >
                <Label htmlFor="replacement-passkey-name">
                    {t('stepUp.passkeyName')}
                </Label>
                <Input
                    id="replacement-passkey-name"
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                    maxLength={100}
                    required
                />
                {hasError ? <InputError message={t('stepUp.invalid')} /> : null}
                <Button type="submit" disabled={isRegistering}>
                    {t('stepUp.replacePasskey')}
                </Button>
            </form>
        </AuthLayout>
    );
}
