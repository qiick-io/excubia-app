<?php

declare(strict_types=1);

use App\Models\User;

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
        ->assertSee('This browser')
        ->assertDontSee('Sign out all browsers')
        ->click('Confirm your sign-in')
        ->assertPathIs(route('password.confirm', absolute: false))
        ->type('password', 'password')
        ->click('[data-test="confirm-password-button"]')
        ->assertPathIs($settings)
        ->press('Sign out all browsers')
        ->assertSee('This will sign you out of your current browser.')
        ->click('[data-test="confirm-destructive"]')
        ->assertPathIs(route('login', absolute: false))
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
