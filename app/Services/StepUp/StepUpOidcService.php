<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use Illuminate\Http\Request;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Enums\TokenEndpointAuthMethodEnum;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Services\DiscoveryService;
use Qiick\Oidc\Services\IdentityProviderHttpService;
use Qiick\Oidc\Services\IdTokenValidatorService;

/** Uses the existing registered OIDC callback and validates the package-owned ceremony. */
final readonly class StepUpOidcService
{
    public const string ATTEMPTS = 'identity_confirmation.oidc';

    public function __construct(
        private ProviderConfigurationRepositoryContract $providers,
        private DiscoveryService $discovery,
        private IdentityProviderHttpService $http,
        private IdTokenValidatorService $tokens,
    ) {}

    /** @param array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string} $parameters */
    public function redirect(string $issuer, array $parameters): string
    {
        $provider = $this->providers->configuration();
        abort_unless($provider->issuer === $issuer, 403);
        $metadata = $this->discovery->discover($provider);
        $levels = config()->array('access.step_up.oidc_mfa_acr')[$issuer] ?? [];
        $attempts = app(Request::class)->session()->get(self::ATTEMPTS, []);
        $attempts[$parameters['state']] = $parameters['nonce'];
        app(Request::class)->session()->put(self::ATTEMPTS, array_slice($attempts, -10, preserve_keys: true));

        return $metadata->authorizationEndpoint.(str_contains($metadata->authorizationEndpoint, '?') ? '&' : '?').http_build_query([
            ...$parameters,
            'client_id' => $provider->clientId,
            'redirect_uri' => $provider->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $provider->scopes),
            ...($levels === [] ? [] : ['acr_values' => implode(' ', $levels)]),
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /** Access owns state, PKCE and freshness. The OIDC client validates the signed token and nonce. */
    public function claims(string $issuer, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        $state = app(Request::class)->query('state');
        $nonce = is_string($state) ? app(Request::class)->session()->get(self::ATTEMPTS.'.'.$state) : null;

        if (! is_string($nonce)) {
            return null;
        }

        try {
            $provider = $this->providers->configuration();

            if ($provider->issuer !== $issuer) {
                return null;
            }

            $metadata = $this->discovery->discover($provider);
            $responseIssuer = app(Request::class)->query('iss');
            if (($responseIssuer !== null || $metadata->isAuthorizationResponseIssuerSupported) && $responseIssuer !== $issuer) {
                return null;
            }

            $form = [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'code_verifier' => $verifier,
                'redirect_uri' => $provider->redirectUri,
            ];
            $headers = [];
            if ($provider->isPublicClient()) {
                $form['client_id'] = $provider->clientId;
            } elseif ($provider->tokenEndpointAuthMethod === TokenEndpointAuthMethodEnum::ClientSecretPost) {
                $form['client_id'] = $provider->clientId;
                $form['client_secret'] = (string) $provider->clientSecret;
            } else {
                $headers['Authorization'] = 'Basic '.base64_encode(urlencode($provider->clientId).':'.urlencode((string) $provider->clientSecret));
            }

            $response = $this->http->postForm($metadata->tokenEndpoint, $form, $headers);
            $token = $response['id_token'] ?? null;
            $accessToken = $response['access_token'] ?? null;
            if (! is_string($token) || ! is_string($accessToken)) {
                return null;
            }

            $claims = $this->tokens->validate($token, $metadata, $provider, $nonce, $accessToken);
            $authenticatedAt = $claims['auth_time'] ?? null;
            $amr = $claims['amr'] ?? [];
            $acr = $claims['acr'] ?? null;

            return is_int($authenticatedAt) || (is_float($authenticatedAt) && is_finite($authenticatedAt))
                ? new StepUpIdentityData($issuer, $claims['sub'], $nonce, (int) $authenticatedAt, is_string($acr) ? $acr : null, is_array($amr) ? array_values(array_filter($amr, is_string(...))) : [])
                : null;
        } catch (OidcException) {
            return null;
        }
    }
}
