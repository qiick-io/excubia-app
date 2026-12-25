<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use Illuminate\Http\Request;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\StepUpAuthenticationService;

/** Uses the existing registered OIDC callback and validates the package-owned ceremony. */
final readonly class StepUpOidcService
{
    public const string ATTEMPTS = 'identity_confirmation.oidc';

    public function __construct(
        private ProviderConfigurationRepositoryContract $providers,
        private StepUpAuthenticationService $stepUp,
    ) {}

    /** @param array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string} $parameters */
    public function redirect(string $issuer, array $parameters): string
    {
        abort_unless($this->providers->configuration()->issuer === $issuer, 403);
        $levels = config()->array('access.step_up.oidc_mfa_acr')[$issuer] ?? [];
        $url = $this->stepUp->authorizationUrl($issuer, [
            ...$parameters,
            ...($levels === [] ? [] : ['acr_values' => implode(' ', $levels)]),
        ]);
        $attempts = app(Request::class)->session()->get(self::ATTEMPTS, []);
        $attempts[$parameters['state']] = $parameters['nonce'];
        app(Request::class)->session()->put(self::ATTEMPTS, array_slice($attempts, -10, preserve_keys: true));

        return $url;
    }

    /** Access owns state, PKCE and freshness. The OIDC client validates the signed token and nonce. */
    public function claims(string $issuer, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        $request = app(Request::class);
        $state = $request->query('state');
        $nonce = is_string($state) ? $request->session()->get(self::ATTEMPTS.'.'.$state) : null;
        $subject = UserIdentity::query()->useWritePdo()
            ->where('user_id', $request->user('web')?->getAuthIdentifier())
            ->where('issuer', $issuer)
            ->value('subject');

        if (! is_string($nonce) || ! is_string($subject)) {
            return null;
        }

        try {
            $identity = $this->stepUp->authenticate($request, $issuer, $subject, $code, $verifier, $nonce);
            // NumericDate may be fractional, which authTime() leaves out.
            $authenticatedAt = $identity->claim('auth_time');

            return is_int($authenticatedAt) || (is_float($authenticatedAt) && is_finite($authenticatedAt))
                ? new StepUpIdentityData($issuer, $identity->subject, $nonce, (int) $authenticatedAt, $identity->acr(), $identity->amr() ?? [])
                : null;
        } catch (OidcException) {
            return null;
        }
    }
}
