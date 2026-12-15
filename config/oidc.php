<?php

declare(strict_types=1);

use App\Http\Middleware\ConfirmBrowserSessionSsoMiddleware;
use App\Http\Middleware\ConfirmMcpOAuthSsoMiddleware;

/*
 * Excubia's overrides of the qiick/laravel-oidc defaults (vendor/qiick/laravel-oidc/config/oidc.php).
 * Only these top-level keys are replaced; every other key keeps the package default.
 *
 * The provider (issuer, client id and secret), JIT, auto-link, SSO-only mode and the button label
 * are NOT read from here or from OIDC_* env vars: they come from Settings → Application
 * (AppServiceProvider::registerOidcBindings()). Only the Docker and lab variables of `http` are
 * env vars.
 */
return [

    'home' => '/dashboard',

    /*
     * `oidc.routes.enabled` stays true even while SSO is off: the three routes then answer 404
     * through OidcSettingsRepositoryService::isEnabled(). Each callback makes token and userinfo
     * calls to the IdP, so redirect and callback keep the throttle they had before (#154).
     */
    'routes' => [

        'enabled' => true,

        'prefix' => 'auth/oidc',

        'middleware' => ['web', 'throttle:10,1,oidc', ConfirmMcpOAuthSsoMiddleware::class, ConfirmBrowserSessionSsoMiddleware::class, 'guest'],

    ],

    /*
     * The package defaults, listed so .env.example documents their env vars. `discovery_base` and
     * `server_origin` serve Docker setups where the app reaches the IdP under another host than
     * the browser; `allow_private_hosts` lets the SSRF guard accept a private-network IdP (only an explicit true:
     * an off value or a typo keeps private hosts refused).
     */
    /*
     * An SSO login skips Excubia's TOTP challenge when the signed id_token proves MFA at the IdP
     * (OidcSecondFactorChallengeService): `amr` contains `mfa`, or Signaculum's MFA `acr`. Since
     * 1.0.0-beta.9 the package trusts these claims only when told to.
     */
    'mfa' => [
        'trust_provider' => true,
        'amr_values' => ['mfa'],
        'acr_values' => ['urn:qiick:loa:mfa'],
    ],

    'http' => [

        'timeout_seconds' => 10,

        'discovery_base' => env('OIDC_DISCOVERY_BASE'),

        'server_origin' => env('OIDC_SERVER_ORIGIN'),

        // Literal only (package RC): set true in a reviewed local/lab commit for a private IdP.
        // Never from OIDC_ALLOW_PRIVATE_HOSTS — that variable refuses the boot.
        'allow_private_hosts' => false,

    ],

];
