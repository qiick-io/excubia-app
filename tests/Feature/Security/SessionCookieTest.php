<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Session;

/**
 * Security review (#51): the session cookie is Secure by default on an https install, and
 * SESSION_SECURE_COOKIE still overrides it.
 */
function sessionCookieConfig(array $env): array
{
    $previous = [$_ENV, $_SERVER];

    foreach ($env as $key => $value) {
        unset($_ENV[$key], $_SERVER[$key]);

        if ($value !== null) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    try {
        return require config_path('session.php');
    } finally {
        [$_ENV, $_SERVER] = $previous;
    }
}

it('marks the session cookie Secure when APP_URL is https', function (?string $appUrl, ?string $override, bool $isSecure) {
    expect(sessionCookieConfig(['APP_URL' => $appUrl, 'SESSION_SECURE_COOKIE' => $override])['secure'])->toBe($isSecure);
})->with([
    'https install' => ['https://excubia.example.com', null, true],
    'plain http (first run on localhost)' => ['http://localhost:8080', null, false],
    'explicit off' => ['https://excubia.example.com', 'false', false],
    'explicit on' => ['http://localhost:8080', 'true', true],
    'numeric on' => ['http://localhost:8080', '1', true],
    'affirmative on' => ['http://localhost:8080', 'yes', true],
    'numeric off' => ['https://excubia.example.com', '0', false],
    'unrecognized value uses secure default' => ['https://excubia.example.com', 'typo', true],
]);

it('round-trips host-bound session, keep-signed-in and CSRF cookies only by their secure names', function () {
    config(['session.secure' => true, 'session.driver' => 'database', 'session.domain' => 'example.com', 'session.path' => '/legacy']);
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        Cookie::flushQueuedCookies();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });
    $user = User::factory()->create();

    // Require actual CSRF validation without relying on the browser's Fetch Metadata headers.
    app()->instance('env', 'local');
    $login = $this->get(route('login'))->assertOk();
    $sessionName = Config::string('session.cookie');
    $sessionCookie = $login->getCookie('__Host-'.$sessionName, decrypt: false);
    $xsrfCookie = $login->getCookie('__Host-XSRF-TOKEN', decrypt: false);
    expect($sessionCookie->isHttpOnly())->toBeTrue()->and($xsrfCookie->isHttpOnly())->toBeFalse();

    $authenticated = $this->call('POST', route('login.store'), [
        'email' => $user->email, 'password' => 'password', 'remember' => true,
    ], ['__Host-'.$sessionName => $sessionCookie->getValue()], server: [
        'HTTP_X_HOST_XSRF_TOKEN' => $xsrfCookie->getValue(),
        'HTTP_X_XSRF_TOKEN' => 'stale-token',
    ])->assertRedirect(route('dashboard'));

    foreach ($authenticated->headers->getCookies() as $cookie) {
        expect($cookie->getName())->toStartWith('__Host-')
            ->and($cookie->getDomain())->toBeNull()
            ->and($cookie->getPath())->toBe('/')
            ->and($cookie->isSecure())->toBeTrue();
    }

    /** @var SessionGuard $guard */
    $guard = Auth::guard('web');
    $rememberName = $guard->getRecallerName();
    $rememberCookie = $authenticated->getCookie('__Host-'.$rememberName, decrypt: false);
    expect($rememberCookie->isHttpOnly())->toBeTrue();
    $this->call('GET', route('dashboard'), cookies: [$rememberName => $rememberCookie->getValue()])->assertRedirect(route('login'));
    $this->call('GET', route('dashboard'), cookies: ['__Host-'.$rememberName => $rememberCookie->getValue()])->assertOk();
});
