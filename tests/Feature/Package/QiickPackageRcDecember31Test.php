<?php

declare(strict_types=1);

use App\Services\OidcSettingsRepositoryService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Config;
use Qiick\Excubia\Laravel\ExceptionPayloadService;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Testing\FakeIdentityProvider;

const EXCUBIA_RC31_ISSUER = 'https://idp.example.com/realms/test';

beforeEach(function (): void {
    if (config('app.key') === null || config('app.key') === '') {
        Config::set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    }

    $this->seed(PermissionSeeder::class);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function enableOidcForDecemberRcSmoke(array $overrides = []): void
{
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true,
        'oidc_issuer' => EXCUBIA_RC31_ISSUER,
        'oidc_client_id' => 'laravel-app',
        'oidc_client_secret' => 'fake-client-secret',
        'oidc_button_label' => 'Company SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
        ...$overrides,
    ]);
}

test('oidc settings expose the provider client secret only through clientSecret after laravel-oidc rc13', function (): void {
    enableOidcForDecemberRcSmoke();

    expect(app(ProviderConfigurationRepositoryContract::class))->toBeInstanceOf(OidcSettingsRepositoryService::class);

    $configuration = app(ProviderConfigurationRepositoryContract::class)->configuration();

    expect($configuration->clientSecret())->toBe('fake-client-secret')
        ->and(json_encode($configuration))->not->toContain('fake-client-secret')
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});

test('excubia-core rc8 masks file URLs in exception messages used for telemetry', function (): void {
    $projectRoot = base_path();

    expect(ExceptionPayloadService::mask('Open file:///opt/example/orders.csv', $projectRoot))->toBe('Open orders.csv')
        ->and(ExceptionPayloadService::mask('Missing:file:///etc/ssl/private/server.key', $projectRoot))->toBe('Missing:server.key');
});

test('oidc login redirect and back-channel logout still work after the december rc upgrades', function (): void {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidcForDecemberRcSmoke();

    $location = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($query['client_id'] ?? null)->toBe('laravel-app');

    $token = $identityProvider->sign(
        $identityProvider->logoutTokenClaims(['jti' => 'excubia-rc31-logout-smoke']),
        ['typ' => 'logout+jwt'],
    );

    $this->post('/auth/oidc/backchannel-logout', ['logout_token' => $token])->assertOk();
});