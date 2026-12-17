<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('identifies this browser and requires confirmation before showing termination actions', function (string $appearance) {
    $user = User::factory()->create();
    $page = visit(route('login', absolute: false));

    if ($appearance === 'dark') {
        $page->inDarkMode();
    } else {
        $page->inLightMode();
    }

    $settings = route('browser-sessions.index', absolute: false);
    $page->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->navigate($settings)
        ->assertPathIs(route('password.confirm', absolute: false));
    confirmBrowserIdentity($page, isDialog: false)
        ->assertPathIs($settings)
        ->assertSee('This browser')
        ->press('Sign out all browsers')
        ->assertSee('This will sign you out of your current browser.')
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($page)
        ->assertPathIs(route('login', absolute: false))
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
