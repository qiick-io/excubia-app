<?php

declare(strict_types=1);

use App\Actions\RevokeBrowserSessionsAction;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

beforeEach(function (): void {
    config(['session.driver' => 'database']);

    // Pest serves both browsers from one container. Clear in-memory state after each response so the next request uses its own cookie.
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });
});

it('keeps two browser sessions independent after sign-in and sign-out', function () {
    $user = User::factory()->create();
    $dashboard = route('dashboard', absolute: false);
    $login = route('login', absolute: false);

    $firstBrowser = visit($login)->inLightMode()
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard);

    $secondBrowser = visit($login)->inDarkMode()
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard);

    $firstBrowser->navigate($dashboard)
        ->assertPathIs($dashboard)
        ->assertScript('history.state?.page instanceof ArrayBuffer', true);
    $historyKey = $firstBrowser->script('() => sessionStorage.getItem("historyKey")');
    expect($historyKey)->toBeString();

    $firstBrowser
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs($login);
    expect($firstBrowser->script('() => sessionStorage.getItem("historyKey") === '.json_encode($historyKey, JSON_THROW_ON_ERROR)))->toBeFalse();

    $firstBrowser->script('() => { window.history.back(); }');
    $firstBrowser->assertVisible('input[name="email"]')
        ->assertMissing('[data-test="sidebar-menu-button"]')
        ->navigate($dashboard)
        ->assertPathIs($login);

    $secondBrowser->navigate($dashboard)
        ->assertPathIs($dashboard)
        ->assertNoJavaScriptErrors();
});

it('revalidates Back before restoring an expired or remotely revoked private page', function (bool $isRevoked): void {
    $user = User::factory()->create();
    $login = route('login', absolute: false);
    $profile = route('profile.edit', absolute: false);

    $browser = visit($login)->inLightMode()
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs(route('dashboard', absolute: false))
        ->assertScript('history.state?.page instanceof ArrayBuffer', true)
        ->click('a[data-sidebar="menu-button"][href="'.$profile.'"]')
        ->assertPathIs($profile);

    $historyKey = $browser->script('() => sessionStorage.getItem("historyKey")');
    expect($historyKey)->toBeString();
    $session = BrowserSession::query()->where('user_id', $user->id)->sole();

    if ($isRevoked) {
        app(RevokeBrowserSessionsAction::class)->execute($user->id, onlyPublicId: $session->public_id);
    } else {
        $session->update(['last_activity_at' => now()->subMinutes(config()->integer('session.lifetime') + 1)]);
    }

    $browser->script('() => { window.history.back(); }');
    $browser->page()->waitForFunction('(login) => window.location.pathname === login', $login);
    $browser->assertVisible('input[name="email"]')
        ->assertMissing('[data-test="sidebar-menu-button"]');
    expect($browser->script('() => sessionStorage.getItem("historyKey") === '.json_encode($historyKey, JSON_THROW_ON_ERROR)))->toBeFalse();
})->with(['remote revocation' => true, 'idle timeout' => false]);
