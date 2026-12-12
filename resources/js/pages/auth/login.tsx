import { Form, Head, router, usePage } from '@inertiajs/react';
import { UserCancelledError } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound, Rocket } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import BrowserSessionTerminationOffer from '@/components/browser-session-termination-offer';
import { PasswordInput } from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import AuthLayout from '@/layouts/auth-layout';
import { configurePasskeysCsrf } from '@/lib/browser-cookies';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import { show as setup } from '@/routes/setup';

type Props = {
    status?: string;
    sessionTerminationOfferKey?: number | null;
    canResetPassword: boolean;
    canManagePasskeys?: boolean;
    canUseOidc?: boolean;
    oidcButtonLabel?: string | null;
    /** The package's `oidc.redirect` URL; null while SSO is off. */
    oidcRedirectUrl?: string | null;
    /** False in SSO-only mode, unless a break-glass admin opened `/login?local=1`. */
    isPasswordLoginVisible?: boolean;
    /** No user exists yet: link to the first-run wizard (#116). */
    needsSetup?: boolean;
};

/**
 * User login form with optional passkey + OIDC sign-in. In SSO-only mode only the SSO button
 * shows; `/login?local=1` brings back the local sign-in for break-glass admins.
 *
 * Conditional WebAuthn autofill (`autofill: true` + `autocomplete="… webauthn"`) is
 * intentionally off. @laravel/passkeys sets shared `isLoading` for the whole autofill
 * ceremony, which can hang indefinitely on some browsers (e.g. Brave) and leaves the
 * passkey button spinning on mount. Sign-in is click-only; the password form stays usable.
 */
export default function Login({
    status,
    sessionTerminationOfferKey = null,
    canResetPassword,
    canManagePasskeys = false,
    canUseOidc = false,
    oidcButtonLabel = null,
    oidcRedirectUrl = null,
    isPasswordLoginVisible = true,
    needsSetup = false,
}: Props) {
    const { t } = useTranslation();
    // OIDC callback rejects redirect here with session errors; Form render-prop
    // errors only cover password POST — surface page-level errors under SSO.
    const pageEmailError = usePage().props.errors?.email;

    const {
        verify,
        isLoading: verifyingPasskey,
        error: passkeyError,
        errorInstance: passkeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyVerify({
        // ponytail: no conditional autofill — package isLoading blocks the CTA until the
        // hung ceremony resolves; upgrade path: call Passkeys.autofill() separately without
        // wiring its pending state to the button.
        autofill: false,
        onSuccess: (response) => {
            if (response.redirect) {
                router.visit(response.redirect);
            } else {
                router.visit('/');
            }
        },
    });

    const passkeyErrorMessage =
        passkeyErrorInstance instanceof UserCancelledError
            ? t('auth.login.passkeyCancelled')
            : passkeyError;

    const passkeyUnavailableHint = !passkeysSupported
        ? typeof window !== 'undefined' && !window.isSecureContext
            ? t('auth.login.passkeysNeedHttps')
            : t('auth.login.passkeysUnsupported')
        : undefined;

    const canUsePasskeys = canManagePasskeys && isPasswordLoginVisible;
    const showAltSignIn = canUsePasskeys || canUseOidc;

    const passkeyButton = (
        <Button
            type="button"
            variant="outline"
            className="w-full"
            disabled={!passkeysSupported || verifyingPasskey}
            data-test="passkey-login-button"
            aria-busy={verifyingPasskey}
            onClick={() => {
                if (passkeysSupported) {
                    configurePasskeysCsrf();
                    void verify();
                }
            }}
        >
            {verifyingPasskey ? <Spinner /> : <KeyRound />}
            {t('auth.login.passkey')}
        </Button>
    );

    return (
        <AuthLayout
            title={t('auth.login.title')}
            description={t('auth.login.description')}
        >
            <Head title={t('auth.login.head')} />
            {sessionTerminationOfferKey !== null && (
                <BrowserSessionTerminationOffer
                    key={sessionTerminationOfferKey}
                />
            )}

            {needsSetup && (
                <Alert data-test="setup-notice">
                    <Rocket />
                    <AlertTitle>{t('auth.setup.notice.title')}</AlertTitle>
                    <AlertDescription>
                        <p>{t('auth.setup.notice.description')}</p>
                        <TextLink href={setup()}>
                            {t('auth.setup.notice.link')}
                        </TextLink>
                    </AlertDescription>
                </Alert>
            )}

            {showAltSignIn && (
                <div className="mb-6 flex flex-col gap-3">
                    {canUseOidc && oidcRedirectUrl && (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                className="w-full"
                                data-test="oidc-login-button"
                                asChild
                            >
                                <a href={oidcRedirectUrl}>
                                    {oidcButtonLabel?.trim()
                                        ? oidcButtonLabel
                                        : t('auth.login.oidc')}
                                </a>
                            </Button>
                            <FieldError
                                id="oidc-login-error"
                                data-test="oidc-login-error"
                            >
                                {pageEmailError}
                            </FieldError>
                        </>
                    )}
                    {canUsePasskeys &&
                        (passkeyUnavailableHint ? (
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <span className="inline-flex w-full">
                                        {passkeyButton}
                                    </span>
                                </TooltipTrigger>
                                <TooltipContent>
                                    {passkeyUnavailableHint}
                                </TooltipContent>
                            </Tooltip>
                        ) : (
                            passkeyButton
                        ))}
                    {canUsePasskeys && passkeyErrorMessage ? (
                        <FieldError id="passkey-error">
                            {passkeyErrorMessage}
                        </FieldError>
                    ) : null}
                    {isPasswordLoginVisible && (
                        <div className="relative py-1">
                            <div className="absolute inset-0 flex items-center">
                                <span className="w-full border-t" />
                            </div>
                            <div className="relative flex justify-center text-xs uppercase">
                                <span className="bg-background px-2 text-muted-foreground">
                                    {t('auth.login.orContinueWithEmail')}
                                </span>
                            </div>
                        </div>
                    )}
                </div>
            )}

            {isPasswordLoginVisible && (
                <Form
                    {...store.form()}
                    resetOnSuccess={['password']}
                    className="flex flex-col gap-6"
                    noValidate
                >
                    {({ processing, errors }) => (
                        <>
                            <FieldGroup className="gap-6">
                                <Field
                                    data-invalid={
                                        errors.email ? true : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="email">
                                        {t('common.emailAddress')}
                                    </FieldLabel>
                                    <Input
                                        id="email"
                                        type="email"
                                        name="email"
                                        required
                                        // eslint-disable-next-line jsx-a11y/no-autofocus -- focus primary field when surface opens
                                        autoFocus
                                        autoComplete="email"
                                        placeholder={t(
                                            'common.emailAddressPlaceholder',
                                        )}
                                        aria-invalid={
                                            errors.email ? true : undefined
                                        }
                                        aria-describedby={
                                            errors.email
                                                ? 'email-error'
                                                : undefined
                                        }
                                    />
                                    <FieldError id="email-error">
                                        {errors.email}
                                    </FieldError>
                                </Field>

                                <Field
                                    data-invalid={
                                        errors.password ? true : undefined
                                    }
                                >
                                    <div className="flex items-center">
                                        <FieldLabel htmlFor="password">
                                            {t('common.password')}
                                        </FieldLabel>
                                        {canResetPassword && (
                                            <TextLink
                                                href={request()}
                                                className="ml-auto text-sm"
                                            >
                                                {t('auth.login.forgotPassword')}
                                            </TextLink>
                                        )}
                                    </div>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        required
                                        autoComplete="current-password"
                                        placeholder={t('common.password')}
                                        aria-invalid={
                                            errors.password ? true : undefined
                                        }
                                        aria-describedby={
                                            errors.password
                                                ? 'password-error'
                                                : undefined
                                        }
                                    />
                                    <FieldError id="password-error">
                                        {errors.password}
                                    </FieldError>
                                </Field>

                                <Field orientation="horizontal">
                                    <Checkbox id="remember" name="remember" />
                                    <FieldLabel htmlFor="remember">
                                        {t('auth.login.rememberMe')}
                                    </FieldLabel>
                                </Field>

                                <Button
                                    type="submit"
                                    className="mt-4 w-full"
                                    disabled={processing}
                                    aria-busy={processing || undefined}
                                    data-test="login-button"
                                >
                                    {processing && <Spinner />}
                                    {processing ? (
                                        <span className="sr-only" role="status">
                                            {t('a11y.loading')}
                                        </span>
                                    ) : null}
                                    {t('auth.login.submit')}
                                </Button>
                            </FieldGroup>
                        </>
                    )}
                </Form>
            )}

            {status && (
                <div
                    className="mb-4 text-center text-sm font-medium text-success"
                    role="status"
                    aria-live="polite"
                >
                    {status}
                </div>
            )}
        </AuthLayout>
    );
}
