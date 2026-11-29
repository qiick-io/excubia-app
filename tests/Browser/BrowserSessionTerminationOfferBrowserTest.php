<?php

declare(strict_types=1);

use App\Models\User;

it('focuses the safe choice and lets the user keep other browser sessions', function (string $appearance) {
    $user = User::factory()->create();
    $page = visit(route('login', absolute: false));

    if ($appearance === 'dark') {
        $page->inDarkMode();
    } else {
        $page->inLightMode();
    }

    $security = route('security.edit', absolute: false);
    $page->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs(route('dashboard', absolute: false))
        ->navigate($security)
        ->assertPathIs(route('password.confirm', absolute: false))
        ->type('password', 'password')
        ->click('[data-test="confirm-password-button"]')
        ->assertPathIs($security)
        ->type('current_password', 'password')
        ->type('password', 'changed-password')
        ->type('password_confirmation', 'changed-password')
        ->press('Save password')
        ->assertSee('Sign out other browsers?');

    expect($page->script('document.activeElement.textContent'))->toBe('Keep sessions');

    $page->press('Keep sessions')
        ->assertMissing('[role="alertdialog"]')
        ->assertPathIs($security)
        ->navigate($security)
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
