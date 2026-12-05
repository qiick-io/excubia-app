<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Enums\ActivityEventEnum;
use App\Models\Activity;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Session;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
});

it('lists usable sessions owned by the viewer and identifies the current browser', function () {
    expect(route('browser-sessions.index', absolute: false))->toBe('/settings/sessions');

    $user = User::factory()->create();
    $register = app(RegisterBrowserSessionAction::class);
    $current = $register->execute($user->id, Date::now(), '2001:db8::1', 'Firefox/1 Linux', false);
    $register->execute($user->id, Date::now()->subDays(2), null, null, true);
    $register->execute(User::factory()->create()->id, Date::now(), null, null, false);

    $this->actingAs($user)->withSession([BrowserSession::SESSION_KEY => $current->public_id])
        ->get(route('browser-sessions.index'))->assertInertia(fn (Assert $page) => $page
        ->component('settings/browser-sessions')
        ->where('isRecentlyConfirmed', false)
        ->has('browserSessions.data', 1)
        ->where('browserSessions.data.0.public_id', $current->public_id)
        ->where('browserSessions.data.0.is_current', true)
        ->where('browserSessions.data.0.ip_address', '2001:db8::1')
        ->where('browserSessions.data.0.device', 'Firefox · Linux'));

    $this->actingAs($user)->get('/settings/browser-sessions')->assertRedirect('/settings/sessions');
});

it('requires recent confirmation and confines single and bulk termination to the viewer', function () {
    $user = User::factory()->create();
    $register = app(RegisterBrowserSessionAction::class);
    $current = $register->execute($user->id, Date::now(), null, null, false);
    $other = $register->execute($user->id, Date::now(), null, null, true);
    $unrelated = $register->execute(User::factory()->create()->id, Date::now(), null, null, false);
    $this->actingAs($user)->withSession([BrowserSession::SESSION_KEY => $current->public_id]);

    $this->delete(route('browser-sessions.destroy', $other->public_id))->assertForbidden();
    $this->get(route('browser-sessions.confirm'))->assertRedirect(route('password.confirm'));
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect(route('browser-sessions.confirm'));
    $this->get(route('browser-sessions.confirm'))->assertRedirect(route('browser-sessions.index'));
    $this->delete(route('browser-sessions.destroy', $unrelated->public_id))->assertNotFound();
    $this->delete(route('browser-sessions.destroy', $other->public_id))->assertRedirect();

    expect(BrowserSession::query()->usable()->pluck('public_id')->all())->toEqualCanonicalizing([$current->public_id, $unrelated->public_id]);
    $this->delete(route('browser-sessions.destroy'))->assertRedirect(route('login'));
    $this->assertGuest();
    expect(BrowserSession::query()->usable()->pluck('public_id')->all())->toBe([$unrelated->public_id]);
    $entries = Activity::query()->where('log_name', 'auth')
        ->where('event', ActivityEventEnum::BrowserSessionsRevoked->value)->get();
    expect($entries)->toHaveCount(2);

    foreach ($entries as $entry) {
        expect((int) $entry->causer_id)->toBe($user->id)
            ->and($entry->properties->get('revoked_count'))->toBe(1)
            ->and($entry->properties->keys()->all())->not->toContain('ip', 'user_agent', 'public_id');
    }
});

it('rejects a previously valid remember cookie after settings revokes that browser', function () {
    config(['session.driver' => 'database']);

    // Load each browser from the cookies on that request.
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        Cookie::flushQueuedCookies();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });

    $user = User::factory()->create();
    $sessionName = Config::string('session.cookie');
    /** @var SessionGuard $guard */
    $guard = Auth::guard('web');
    $rememberName = $guard->getRecallerName();
    $credentials = ['email' => $user->email, 'password' => 'password'];
    $current = $this->post(route('login.store'), $credentials)->assertRedirect(route('dashboard'));
    $remembered = $this->post(route('login.store'), [...$credentials, 'remember' => true])->assertRedirect(route('dashboard'));
    $currentCookies = [$sessionName => $current->getCookie($sessionName, decrypt: false)->getValue()];
    $rememberCookies = [$rememberName => $remembered->getCookie($rememberName, decrypt: false)->getValue()];
    $rememberedSession = BrowserSession::query()->where('user_id', $user->id)->where('is_remembered', true)->sole();

    $this->call('GET', route('dashboard'), cookies: $rememberCookies)->assertOk();
    $this->call('GET', route('browser-sessions.confirm'), cookies: $currentCookies)
        ->assertRedirect(route('password.confirm'));
    $this->call('POST', route('password.confirm.store'), ['password' => 'password'], $currentCookies)
        ->assertRedirect(route('browser-sessions.confirm'));
    $this->call('DELETE', route('browser-sessions.destroy', $rememberedSession->public_id), cookies: $currentCookies)
        ->assertRedirect();

    $this->call('GET', route('dashboard'), cookies: $rememberCookies)->assertRedirect(route('login'));
    $this->call('GET', route('dashboard'), cookies: $currentCookies)->assertOk();
});
