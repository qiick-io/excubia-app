<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Enums\ActivityEventEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function () {
    config(['session.driver' => 'database']);

    // Model separate browsers by reloading guard, cookies and session storage on each request.
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        Cookie::flushQueuedCookies();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });
});

it('offers termination after a verified password change and revokes only the other browser', function () {
    $user = User::factory()->create();
    $grant = recoveryCredentials($user)['grant'];
    $sessionName = Config::string('session.cookie');
    /** @var SessionGuard $guard */
    $guard = Auth::guard('web');
    $rememberName = $guard->getRecallerName();
    $credentials = ['email' => $user->email, 'password' => 'password'];
    $other = $this->post(route('login.store'), [...$credentials, 'remember' => true])->assertRedirect(route('dashboard'));
    $current = $this->post(route('login.store'), $credentials)->assertRedirect(route('dashboard'));
    $currentCookies = [$sessionName => $current->getCookie($sessionName, decrypt: false)->getValue()];
    $otherCookies = [$sessionName => $other->getCookie($sessionName, decrypt: false)->getValue()];
    $rememberCookies = [$rememberName => $other->getCookie($rememberName, decrypt: false)->getValue()];
    $terminate = route('security.revoke-other-browser-sessions');

    $this->call('POST', $terminate, cookies: $currentCookies)->assertForbidden();
    confirmWithBrowserCookies($this, $currentCookies, 'PUT', route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'changed-password',
        'password_confirmation' => 'changed-password',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertOk();
    $this->call('POST', $terminate, cookies: $otherCookies)->assertForbidden();
    $this->call('POST', $terminate, cookies: $currentCookies)->assertRedirect();

    $this->call('GET', route('dashboard'), cookies: $currentCookies)->assertOk();
    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertRedirect(route('login'));
    $this->call('GET', route('dashboard'), cookies: $rememberCookies)->assertRedirect(route('login'));
    $this->call('POST', $terminate, cookies: $currentCookies)->assertForbidden();

    $entry = Activity::query()->where('log_name', 'auth')->where('event', ActivityEventEnum::BrowserSessionsRevoked->value)->sole();
    expect((int) $entry->causer_id)->toBe($user->id)
        ->and($grant->fresh()->revoked_by)->toBe($user->id)
        ->and($entry->properties->get('revoked_count'))->toBe(1)
        ->and($entry->properties->keys()->all())->not->toContain('ip', 'user_agent', 'public_id');
});

it('offers termination to the recovering browser before sign-in and only for the recovered account', function () {
    $user = User::factory()->create();
    $anotherUser = User::factory()->create();
    $grants = collect([$user, $anotherUser])->map(fn (User $owner): ApiKey => ApiKey::factory()->create([
        'owner_id' => $owner->id,
        'organisation_id' => $owner->organisation_id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => (string) Str::uuid(),
    ]));
    $sessionName = Config::string('session.cookie');
    $active = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $unrelated = $this->post(route('login.store'), ['email' => $anotherUser->email, 'password' => 'password'])->assertRedirect();
    $reset = $this->post(route('password.update'), [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'changed-password',
        'password_confirmation' => 'changed-password',
    ])->assertRedirect(route('login'));
    $recoveryCookies = [$sessionName => $reset->getCookie($sessionName, decrypt: false)->getValue()];

    $this->call('GET', route('login'), cookies: $recoveryCookies)->assertInertia(
        fn (AssertableInertia $page) => $page->component('auth/login')->whereType('sessionTerminationOfferKey', 'integer'),
    );
    $this->call('POST', route('security.revoke-other-browser-sessions'), ['user_id' => $anotherUser->id], $recoveryCookies)->assertRedirect();
    expect($grants[0]->fresh()->revocation_reason)->toBe('sessions_revoked')
        ->and($grants[1]->fresh()->revoked_at)->toBeNull();

    $this->call('GET', route('dashboard'), cookies: [$sessionName => $active->getCookie($sessionName, decrypt: false)->getValue()])
        ->assertRedirect(route('login'));
    $this->call('GET', route('dashboard'), cookies: [$sessionName => $unrelated->getCookie($sessionName, decrypt: false)->getValue()])
        ->assertOk();

    $entry = Activity::query()->where('event', ActivityEventEnum::BrowserSessionsRevoked->value)->sole();
    expect((int) $entry->causer_id)->toBe($user->id);
});

it('offers and applies termination after confirming a two-factor authenticator', function () {
    $user = User::factory()->create();
    $sessionName = Config::string('session.cookie');
    $credentials = ['email' => $user->email, 'password' => 'password'];
    $current = $this->post(route('login.store'), $credentials)->assertRedirect();
    $other = $this->post(route('login.store'), $credentials)->assertRedirect();
    $currentCookies = [$sessionName => $current->getCookie($sessionName, decrypt: false)->getValue()];
    $otherCookies = [$sessionName => $other->getCookie($sessionName, decrypt: false)->getValue()];
    $this->call('POST', route('password.confirm.store'), ['password' => 'password'], $currentCookies)->assertRedirect();

    confirmWithBrowserCookies($this, $currentCookies, 'POST', route('two-factor.enable'))->assertRedirect()->assertSessionHasNoErrors();
    $secret = Fortify::currentEncrypter()->decrypt($user->refresh()->two_factor_secret);
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->once()->with($secret, '123456')->andReturn(true);
    // The confirmation that enabled the enrollment also covers its first code (#772).
    $this->call('POST', route('two-factor.confirm'), ['code' => '123456'], $currentCookies)->assertRedirect()->assertSessionHasNoErrors();
    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();
    $this->call('POST', route('password.confirm.store'), ['password' => 'password'], $currentCookies)->assertRedirect();
    $this->call('GET', route('security.edit'), cookies: $currentCookies)->assertInertia(
        fn (AssertableInertia $page) => $page->whereType('sessionTerminationOfferKey', 'integer'),
    );

    $this->call('POST', route('security.revoke-other-browser-sessions'), cookies: $currentCookies)->assertRedirect();
    $this->call('GET', route('dashboard'), cookies: $currentCookies)->assertOk();
    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertRedirect(route('login'));
});

it('prunes expired entries and keeps revocations through their retention window', function () {
    $now = Date::now()->startOfSecond();
    $user = User::factory()->create();
    $register = app(RegisterBrowserSessionAction::class);
    $expired = $register->execute($user->id, $now->subDays(2), null, null, false);
    $active = $register->execute($user->id, $now, '2001:db8::1', 'Safari/1 Macintosh', false);
    $revoked = $register->execute($user->id, $now, null, null, false);
    app(RevokeBrowserSessionsAction::class)->execute($user->id, onlyPublicId: $revoked->public_id);

    $this->artisan('excubia:prune-browser-sessions --dry-run')->expectsOutput('Would prune 1 browser session records.')->assertSuccessful();
    $this->assertModelExists($expired);

    $this->artisan('excubia:prune-browser-sessions')->assertSuccessful();
    $this->assertModelMissing($expired);
    $this->assertModelExists($active);
    $this->assertModelExists($revoked);
    expect(BrowserSession::query()->usable()->pluck('public_id')->all())->toBe([$active->public_id]);
});
