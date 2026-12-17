<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Account → Connected apps: present in the fleet settings map with the empty state
 * until qiick/laravel-mcp-oauth wires real grants (#589).
 */
beforeEach(function () {
    $this->withoutVite();
});

it('renders the connected apps settings page for a signed-in user', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('connected-apps.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/connected-apps')
            ->where('connectedApps', []));
});

it('keeps the admin tab query on the connected apps page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('connected-apps.index', ['tab' => 'admin']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/connected-apps'));
});

it('sends guests to login from connected apps', function () {
    $this->get(route('connected-apps.index'))->assertRedirect(route('login'));
});
