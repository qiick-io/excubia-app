<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Qiick\McpOAuth\Contracts\ConsentStepUpContract;
use Qiick\McpOAuth\Internal\BrowserAuthorizationService;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Reuses Fortify's factors with a one-use proof for the exact OAuth decision. */
final readonly class McpOAuthStepUpService implements ConsentStepUpContract
{
    public const string APPROVE = 'mcp-oauth.approve';

    public const string ADMIN_REVOKE = 'mcp-oauth.admin-revoke';

    public const string PROVIDER = 'identity_provider';

    private const int FRESH_SECONDS = 300;

    private const int LOCK_SECONDS = 5;

    private const string PASSKEY = 'passkey';

    private const string PASSWORD_AND_TOTP = 'password_and_totp';

    public function __construct(
        private GenerateVerificationOptions $generatePasskey,
        private VerifyPasskey $verifyPasskey,
        private TwoFactorAuthenticationProvider $totp,
        private McpOAuthProviderStepUpService $provider,
    ) {}

    /** @return list<string> */
    public function methods(User $user, bool $canUsePasskey): array
    {
        return [
            ...($canUsePasskey && $user->passkeys()->useWritePdo()->exists() ? [self::PASSKEY] : []),
            ...($user->password !== null && $user->hasEnabledTwoFactorAuthentication() ? [self::PASSWORD_AND_TOTP] : []),
            ...($this->provider->canConfirm($user) ? [self::PROVIDER] : []),
        ];
    }

    /** @return array{attempt: string, public_key?: array<string, mixed>, redirect?: string} */
    public function begin(Request $request, User $user, string $purpose, string $target, string $method): array
    {
        abort_unless(in_array($method, $this->methods($user, true), true), 403);
        $context = $this->context($request, $user, $purpose, $target);
        $attempt = Str::random(48);
        $options = $method === self::PASSKEY ? ($this->generatePasskey)($user) : null;

        $attemptKey = $context.':attempt:'.hash('sha256', $attempt);
        Cache::put($attemptKey, [
            'method' => $method,
            'options' => $options === null ? null : WebAuthn::toJson($options),
        ], self::FRESH_SECONDS);

        return [
            'attempt' => $attempt,
            ...($options === null ? [] : ['public_key' => WebAuthn::toBrowserArray($options)]),
            ...($method === self::PROVIDER ? ['redirect' => $this->provider->begin($request, $attempt, $purpose, $target)] : []),
        ];
    }

    public function recordProviderConfirmation(Request $request, User $user, string $purpose, string $target, string $attempt, int $authenticationTime): bool
    {
        if ($purpose === self::APPROVE && $request->session()->get('authToken') !== $target) {
            return false;
        }

        $attemptKey = $this->context($request, $user, $purpose, $target).':attempt:'.hash('sha256', $attempt);

        return (Cache::get($attemptKey)['method'] ?? null) === self::PROVIDER
            && Cache::put($attemptKey.':provider-confirmed', $authenticationTime, self::FRESH_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{method: string, expires_at: int, proof: string}
     */
    public function verify(Request $request, User $user, string $purpose, string $target, string $attempt, array $credentials): array
    {
        $context = $this->context($request, $user, $purpose, $target);
        $attemptKey = $context.':attempt:'.hash('sha256', $attempt);
        $confirmation = Cache::lock($attemptKey.':lock', self::LOCK_SECONDS)->get(fn () => Cache::pull($attemptKey));
        abort_unless(is_array($confirmation), 423);
        $method = $confirmation['method'];
        $now = Date::now()->unix();
        $authenticationTime = $method === self::PROVIDER ? Cache::pull($attemptKey.':provider-confirmed') : $now;
        $expiresAt = is_int($authenticationTime) ? $authenticationTime + self::FRESH_SECONDS : 0;
        $isValid = match ($method) {
            self::PASSKEY => $this->verifyAssertion($user, $credentials['assertion'] ?? null, $confirmation['options']),
            self::PASSWORD_AND_TOTP => $this->verifyPasswordAndCode($user, $credentials),
            self::PROVIDER => $expiresAt > $now && $this->provider->canConfirm($user),
            default => false,
        };
        activity('auth')->causedBy($user)->event('oauth_step_up')
            ->withProperties(['purpose' => $purpose, 'method' => $method, 'outcome' => $isValid ? 'confirmed' : 'denied'])
            ->log('OAuth identity confirmation');
        abort_unless($isValid, 422);

        $proof = Str::random(48);
        Cache::put($context.':proof:'.hash('sha256', $proof), $method, $expiresAt - $now);

        return ['method' => $method, 'expires_at' => $expiresAt, 'proof' => $proof];
    }

    public function ensureConfirmed(Request $request, Authenticatable $user, string $purpose, string $target): void
    {
        $user = $this->browserUser($request, $user);
        $context = $this->context($request, $user, $purpose, $target);
        $proof = $request->header('X-OAuth-Step-Up');
        abort_unless(is_string($proof) && preg_match('/\A[a-zA-Z0-9]{48}\z/', $proof) === 1, 423);

        $key = $context.':proof:'.hash('sha256', $proof);
        $method = Cache::lock($key.':lock', self::LOCK_SECONDS)->get(fn () => Cache::pull($key));
        abort_unless(in_array($method, [self::PASSKEY, self::PASSWORD_AND_TOTP, self::PROVIDER], true)
            && ($method !== self::PROVIDER || $this->provider->canConfirm($user)), 423);
    }

    public function browserUser(Request $request, ?Authenticatable $user): User
    {
        abort_unless(
            $user instanceof User && $request->hasSession() && ! $request->session()->has('impersonated_by')
            && BrowserAuthorizationService::hasAllowedHeaders($request->headers->all('Authorization')),
            403,
        );
        $fresh = User::query()->useWritePdo()->find($user->id);
        abort_unless($fresh instanceof User && $fresh->is_active, 403);

        return $fresh;
    }

    private function context(Request $request, User $user, string $purpose, string $target): string
    {
        $passkeyIds = $user->passkeys()->useWritePdo()->orderBy('id')->pluck('id')->all();
        $state = [
            $purpose, $target, $request->session()->getId(), $user->getAuthIdentifier(),
            $user->password, $user->two_factor_secret, $user->two_factor_recovery_codes,
            $user->hasEnabledTwoFactorAuthentication(), $passkeyIds,
        ];

        return 'mcp-oauth:step-up:'.hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), config()->string('app.key'));
    }

    /** @param array<string, mixed> $credentials */
    private function verifyPasswordAndCode(User $user, array $credentials): bool
    {
        $password = $credentials['password'] ?? null;
        $code = $credentials['code'] ?? null;

        return $user->password !== null && $user->two_factor_secret !== null && $user->hasEnabledTwoFactorAuthentication()
            && is_string($password) && is_string($code) && Hash::check($password, $user->password)
            && $this->totp->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code);
    }

    private function verifyAssertion(User $user, mixed $credential, string $options): bool
    {
        try {
            $assertion = WebAuthn::fromJson(json_encode($credential, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
        } catch (Throwable) {
            return false;
        }

        try {
            ($this->verifyPasskey)($assertion, WebAuthn::fromJson($options, PublicKeyCredentialRequestOptions::class), $user);
        } catch (InvalidPasskeyException) {
            return false;
        }

        return true;
    }
}
