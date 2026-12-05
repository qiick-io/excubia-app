import { Form, Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { store as storeAdmin } from '@/routes/setup/admin';

type Props = { step: 'admin'; passwordRules: string };

/**
 * First-run wizard (#116): create the first admin through the one-time setup link.
 * Once any user exists, GET /setup renders auth/setup-closed instead of this page.
 */
export default function Setup({ passwordRules }: Props) {
    const { t } = useTranslation();

    return (
        <AuthLayout
            title={t('auth.setup.admin.title')}
            description={t('auth.setup.admin.description')}
        >
            <Head title={t('auth.setup.head')} />
            <AdminStep passwordRules={passwordRules} />
        </AuthLayout>
    );
}

/** The one-time token of `excubia:setup-link`, from the `#token=` fragment the server never sees. */
function readSetupToken(): string {
    return (
        new URLSearchParams(window.location.hash.slice(1)).get('token') ?? ''
    );
}

/**
 * The first account, created as super-admin and logged in. The one-time setup link's
 * token rides along in the form: the server creates the account only for its holder. Without
 * it, the step explains how to get the link.
 */
function AdminStep({ passwordRules }: { passwordRules: string }) {
    const { t } = useTranslation();
    // Read after mount: the fragment exists only in the browser.
    const [setupToken, setSetupToken] = useState('');

    useEffect(() => setSetupToken(readSetupToken()), []);

    if (setupToken === '') {
        return (
            <p className="text-sm text-muted-foreground">
                {t('auth.setup.locked.description')}
            </p>
        );
    }

    return (
        <Form
            {...storeAdmin.form()}
            resetOnSuccess={['password', 'password_confirmation']}
            noValidate
        >
            {({ processing, errors }) => (
                <FieldGroup className="gap-6">
                    <input
                        type="hidden"
                        name="setup_token"
                        value={setupToken}
                    />
                    <TextField
                        name="first_name"
                        label={t('common.firstName')}
                        autoComplete="given-name"
                        error={errors.first_name}
                        isRequired
                        hasAutoFocus
                    />
                    <TextField
                        name="last_name"
                        label={t('common.lastName')}
                        autoComplete="family-name"
                        error={errors.last_name}
                    />
                    <TextField
                        name="email"
                        type="email"
                        label={t('common.emailAddress')}
                        autoComplete="email"
                        error={errors.email}
                        isRequired
                    />
                    <Field data-invalid={errors.password ? true : undefined}>
                        <FieldLabel htmlFor="password">
                            {t('common.password')}
                        </FieldLabel>
                        <PasswordInput
                            id="password"
                            name="password"
                            required
                            autoComplete="new-password"
                            passwordrules={passwordRules}
                            aria-invalid={errors.password ? true : undefined}
                            aria-describedby={
                                errors.password ? 'password-error' : undefined
                            }
                        />
                        <FieldError id="password-error">
                            {errors.password}
                        </FieldError>
                    </Field>
                    <Field>
                        <FieldLabel htmlFor="password_confirmation">
                            {t('common.confirmPassword')}
                        </FieldLabel>
                        <PasswordInput
                            id="password_confirmation"
                            name="password_confirmation"
                            required
                            autoComplete="new-password"
                        />
                    </Field>
                    <SubmitButton
                        label={t('auth.setup.admin.submit')}
                        isProcessing={processing}
                    />
                </FieldGroup>
            )}
        </Form>
    );
}

type TextFieldProps = {
    name: string;
    label: string;
    type?: 'text' | 'email';
    autoComplete?: string;
    description?: string;
    error?: string;
    isRequired?: boolean;
    hasAutoFocus?: boolean;
};

/**
 * One labelled text input with its validation error, wired for screen readers.
 */
function TextField({
    name,
    label,
    type = 'text',
    autoComplete,
    description,
    error,
    isRequired = false,
    hasAutoFocus = false,
}: TextFieldProps) {
    const describedBy = [
        description ? `${name}-description` : null,
        error ? `${name}-error` : null,
    ]
        .filter(Boolean)
        .join(' ');

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={name}>{label}</FieldLabel>
            <Input
                id={name}
                name={name}
                type={type}
                required={isRequired}
                // eslint-disable-next-line jsx-a11y/no-autofocus -- focus primary field when the step opens
                autoFocus={hasAutoFocus}
                autoComplete={autoComplete}
                aria-invalid={error ? true : undefined}
                aria-describedby={describedBy || undefined}
            />
            {description && (
                <FieldDescription id={`${name}-description`}>
                    {description}
                </FieldDescription>
            )}
            <FieldError id={`${name}-error`}>{error}</FieldError>
        </Field>
    );
}

/**
 * Full-width submit button with the busy state of the auth forms.
 */
function SubmitButton({
    label,
    isProcessing,
}: {
    label: string;
    isProcessing: boolean;
}) {
    const { t } = useTranslation();

    return (
        <Button
            type="submit"
            className="w-full"
            disabled={isProcessing}
            aria-busy={isProcessing || undefined}
        >
            {isProcessing && <Spinner />}
            {isProcessing ? (
                <span className="sr-only" role="status">
                    {t('a11y.loading')}
                </span>
            ) : null}
            {label}
        </Button>
    );
}
