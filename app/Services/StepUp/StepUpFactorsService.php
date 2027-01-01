<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use App\Services\OidcBreakGlassPolicyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Services\SsoOnlyModeService;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Reads the live account and adapts Fortify's authenticators to shared confirmation. */
final readonly class StepUpFactorsService
{
    public const string RECOVERED_SIGN_IN = 'identity_confirmation.recovered';

    public const string VERIFIED_PASSWORD_USER = 'identity_confirmation.verified_password_user';

    public function __construct(
        private ProviderConfigurationRepositoryContract $providers,
        private SsoOnlyModeService $ssoOnly,
        private OidcBreakGlassPolicyService $breakGlassPolicy,
        private GenerateVerificationOptions $options,
        private VerifyPasskey $passkey,
    ) {}

    public function read(Request $request, User $user, ?string $recentFlow = null): StepUpFactorsData
    {
        $live = $user->newQuery()->useWritePdo()->findOrFail($user->id);
        $passkeyIds = $live->passkeys()->useWritePdo()->orderBy('credential_id')->get(['credential_id'])->map(fn ($passkey): string => $passkey->credential_id)->values()->all();
        $identity = $this->providers->isEnabled()
            ? $live->identities()->useWritePdo()->where('issuer', $this->providers->configuration()->issuer)->first()
            : null;
        $hasPassword = $live->password !== null && $this->ssoOnly->canUseLocalLogin($live);
        $recoveryGeneration = DB::table('user_recovery_code_generations')->useWritePdo()->where('user_id', $live->id)->value('generation');
        $credentials = [
            $live->email, $live->password, $hasPassword, $live->two_factor_secret,
            $live->two_factor_confirmed_at?->getTimestamp(), $recoveryGeneration,
            $identity?->issuer, $identity?->subject, $passkeyIds,
        ];
        if ($recentFlow !== null) {
            // shortcut: Access compares versions for reusable grants, remove the flow here when it compares actions.
            $credentials['recent_flow'] = $recentFlow;
        }

        return new StepUpFactorsData(
            credentialVersion: hash_hmac('sha256', serialize($credentials), Crypt::getKey()),
            hasPassword: $hasPassword,
            hasTotp: $live->hasEnabledTwoFactorAuthentication(),
            passkeyIds: array_values($passkeyIds),
            webauthnHandle: rtrim(strtr(base64_encode($live->getPasskeyUserHandle()), '+/', '-_'), '='),
            issuer: $identity?->issuer,
            subject: $identity?->subject,
            hasRecoveryCode: $live->recoveryCodes() !== [],
            isRecoveredSession: $request->hasSession() && (bool) $request->session()->get(self::RECOVERED_SIGN_IN),
            totpGeneration: $live->two_factor_secret === null ? null : hash_hmac('sha256', $live->two_factor_secret, Crypt::getKey()),
        );
    }

    /**
     * Whether removing a passkey or the authenticator app leaves the account a way to sign in.
     * In SSO-only mode a local sign-in is break-glass: a passkey, or the password with a
     * confirmed authenticator app. The password alone is refused there.
     */
    public function canSignInWithout(User $user, ?Passkey $passkey = null, bool $isAuthenticatorRemoved = false): bool
    {
        $live = $user->newQuery()->useWritePdo()->findOrFail($user->id);
        if ($this->providers->isEnabled()
            && $live->identities()->useWritePdo()->where('issuer', $this->providers->configuration()->issuer)->exists()) {
            return true;
        }

        $hasPasskey = $live->passkeys()->useWritePdo()->when($passkey !== null, fn ($passkeys) => $passkeys->whereKeyNot($passkey?->getKey()))
            ->lockForUpdate()->exists();
        if (! $this->ssoOnly->isActive()) {
            return $hasPasskey || $live->password !== null;
        }

        // An account that cannot sign in locally today loses nothing.
        return ! $this->ssoOnly->canUseLocalLogin($live)
            || $hasPasskey || ($live->password !== null && $live->hasEnabledTwoFactorAuthentication() && ! $isAuthenticatorRemoved);
    }

    /**
     * Whether removing a passkey or the authenticator app would leave SSO-only mode without any
     * break-glass account, also when this person can still sign in through SSO.
     * shortcut: two super-admins removing their last factors at the same moment both pass, lock the users if that ever matters.
     */
    public function isLastBreakGlassFactor(User $user, ?Passkey $passkey = null, bool $isAuthenticatorRemoved = false): bool
    {
        $live = $user->newQuery()->useWritePdo()->findOrFail($user->id);

        if (! $this->ssoOnly->isActive() || ! $this->breakGlassPolicy->isBreakGlassAccount($live)) {
            return false;
        }

        $keepsPasskey = $live->passkeys()->useWritePdo()->when($passkey !== null, fn ($passkeys) => $passkeys->whereKeyNot($passkey?->getKey()))->exists();
        $keepsPassword = ! $isAuthenticatorRemoved && $live->password !== null && $live->hasEnabledTwoFactorAuthentication();

        return ! $keepsPasskey && ! $keepsPassword && ! $this->breakGlassPolicy->hasBreakGlassAccount(except: $live);
    }

    /** Verify against the same Fortify window, returning the exclusive end of the last matching step. */
    public function totpReplayUntil(User $user, #[\SensitiveParameter] string $code): ?int
    {
        $secret = $user->two_factor_secret;
        if ($secret === null || preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
            return null;
        }

        $engine = new Google2FA;
        $window = (int) config('fortify-options.two-factor-authentication.window', $engine->getWindow());
        $seconds = $engine->getKeyRegeneration();
        $step = intdiv(Date::now()->getTimestamp(), $seconds);
        $decrypted = Fortify::currentEncrypter()->decrypt($secret);

        for ($candidate = $step + $window; $candidate >= $step - $window; $candidate--) {
            if ($engine->verifyKey($decrypted, $code, 0, $candidate)) {
                return ($candidate + $window + 1) * $seconds;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function options(User $user): array
    {
        return WebAuthn::toBrowserArray(($this->options)($user));
    }

    /** @param array<array-key, mixed> $assertion
     * @param  array<string, mixed>  $options
     */
    public function verifyPasskey(User $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        try {
            $credential = WebAuthn::fromJson(json_encode($assertion, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $challenge = WebAuthn::fromJson(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class);
            ($this->passkey)($credential, $challenge, $user);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
