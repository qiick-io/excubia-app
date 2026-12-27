<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Middleware\TrustProxies;
use Inertia\Inertia;
use Qiick\HttpBasics\Security\SecurityHeadersPolicyData;

/**
 * Security headers (#153) through qiick/laravel-http-basics, configured in config/http-basics.php.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

afterEach(function () {
    TrustProxies::flushState();
});

/** The package reads its policy once into a singleton: rebuild it after a config change. */
function hstsMaxAge(int $seconds): void
{
    config(['http-basics.security.hsts.max_age_seconds' => $seconds]);
    app()->forgetInstance(SecurityHeadersPolicyData::class);
}

it('sends the anti-framing and baseline headers on guest and signed-in pages', function () {
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    foreach ([$this->get(route('login')), $this->actingAs($user)->get(route('dashboard')), $this->actingAs($user)->get(route('projects.index'))] as $response) {
        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()')
            ->assertHeaderMissing('Strict-Transport-Security');
    }
});

it('sends the headers on redirects too', function () {
    $this->get(route('dashboard'))->assertRedirect()->assertHeader('X-Frame-Options', 'DENY');
});

it('uses a fresh nonce in the document and enforces the global CSP directives', function () {
    $first = $this->get(route('login'))->assertOk();
    $second = $this->get(route('login'))->assertOk();
    $header = 'Content-Security-Policy';

    foreach ([$first, $second] as $response) {
        $policy = $response->headers->get($header) ?? '';
        expect($policy)->toContain("object-src 'none'", "base-uri 'none'", "frame-ancestors 'none'", "'strict-dynamic'");
        expect(preg_match("/'nonce-([^']+)'/", $policy, $matches))->toBe(1);
        $response->assertSee('<script nonce="'.$matches[1].'">', escape: false);
    }

    expect($first->headers->get($header))->not->toBe($second->headers->get($header));
    $this->get('/missing-page')->assertNotFound()->assertHeaderContains($header, "base-uri 'none'");
});

it('prevents browser caching of session pages, Inertia payloads and error responses', function () {
    $this->get(route('login'))->assertOk()->assertHeaderContains('Cache-Control', 'no-store');

    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $this->get(route('dashboard'))->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
    $this->get(route('dashboard'), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertHeaderContains('Cache-Control', 'no-store');
    $this->get('/missing-page')->assertNotFound()->assertHeaderContains('Cache-Control', 'no-store');
});

it('prevents browser caching of authenticated JSON', function () {
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($user)->getJson(route('notifications.index'))
        ->assertOk()
        ->assertHeaderContains('Cache-Control', 'no-store');
});

it('publishes a one-year HSTS max-age by default', function () {
    expect(config('http-basics.security.hsts.max_age_seconds'))->toBe(31536000);
});

it('sends HSTS only on https requests and only when configured', function () {
    hstsMaxAge(0);
    $this->get('https://localhost/login')->assertOk()->assertHeaderMissing('Strict-Transport-Security');

    hstsMaxAge(31536000);

    $this->get('http://localhost/login')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    $this->get('https://localhost/login')->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('sends HSTS behind a trusted TLS proxy, and not when the proxy is untrusted', function () {
    // #478: the forwarded scheme counts only from a trusted proxy (TRUSTED_PROXIES).
    hstsMaxAge(31536000);
    config(['app.url' => 'https://excubia.example']);
    $forwardedHttps = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'];

    $this->get('http://localhost/login', $forwardedHttps)->assertOk()->assertHeaderMissing('Strict-Transport-Security');

    TrustProxies::at('*');

    $this->get('http://localhost/login', $forwardedHttps)->assertOk()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('sends HSTS behind the Laravel Cloud load balancer without TRUSTED_PROXIES', function () {
    hstsMaxAge(31536000);
    $_SERVER['LARAVEL_CLOUD'] = '1';

    try {
        $this->get('http://localhost/login', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'])
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    } finally {
        unset($_SERVER['LARAVEL_CLOUD']);
    }
});

it('gives every response a request id, an error and a machine door too', function () {
    $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Request-Id');
    $this->postJson('/api/v1/reports')->assertUnauthorized()->assertHeader('X-Request-Id');
});

it('keeps X-Frame-Options off JSON responses and gives the HTML health check the web set', function () {
    // /up is an HTML page, not a machine door: since qiick/laravel-http-basics it gets the web set.
    $this->get('/up')->assertOk()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->postJson('/api/v1/reports')->assertUnauthorized()
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderContains('Cache-Control', 'no-store');
});

it('lets no environment variable weaken CSP enforcement', function () {
    putenv('HTTP_BASICS_CSP_MODE=off');

    try {
        $config = require base_path('config/http-basics.php');
    } finally {
        putenv('HTTP_BASICS_CSP_MODE');
    }

    expect($config['security']['csp']['mode'])->toBe('enforce')
        ->and(file_get_contents(base_path('config/http-basics.php')))->not->toContain("env('HTTP_BASICS_CSP_MODE'");
});
