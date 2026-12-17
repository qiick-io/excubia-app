<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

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
        ->assertPathIs(route('password.confirm', absolute: false));
    confirmBrowserIdentity($page, isDialog: false)
        ->assertPathIs($security)
        ->type('current_password', 'password')
        ->fill('[name="password"]', 'changed-password')
        ->type('password_confirmation', 'changed-password')
        ->press('Save password');
    confirmBrowserIdentity($page)->assertSee('Sign out other browsers?');

    expect($page->script('document.activeElement.textContent'))->toBe('Keep sessions');

    $page->press('Keep sessions')
        ->assertMissing('[role="alertdialog"]')
        ->assertPathIs($security);
    confirmBrowserIdentity($page->navigate($security), isDialog: false, value: 'changed-password')
        ->assertPathIs($security)
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
