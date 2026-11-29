<?php

declare(strict_types=1);

use App\Models\User;

it('uses the host-bound names for sign-in and for a browser-written preference', function (string $appearance) {
    // Chromium accepts Secure cookies on the loopback origin used by browser tests.
    config(['session.secure' => true]);
    $user = User::factory()->create();
    $page = visit(route('login', absolute: false));

    if ($appearance === 'dark') {
        $page->inDarkMode();
    } else {
        $page->inLightMode();
    }

    expect($page->script("document.cookie.split('; ').some(cookie => cookie.startsWith('__Host-XSRF-TOKEN='))"))->toBeTrue();
    $page->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs(route('dashboard', absolute: false))
        ->click('[data-slot="sidebar-trigger"]')
        ->assertNoJavaScriptErrors();

    expect($page->script("document.cookie.split('; ').some(cookie => cookie.startsWith('__Host-sidebar_state='))"))->toBeTrue();
})->with(['light', 'dark']);
