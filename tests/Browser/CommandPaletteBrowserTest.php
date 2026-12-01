<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * The command palette (#274): opened from the header or with ⌘K / Ctrl+K, it finds a project
 * through the server search and opens it, and every Settings page from the menus, in light and
 * dark.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('opens from the header, finds a project and navigates to it', function (string $scheme) {
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $project = Project::factory()->create(['name' => 'Billing API', 'slug' => 'billing-api']);
    $this->actingAs($admin);

    $path = route('dashboard', absolute: false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->click('button[aria-haspopup="dialog"][aria-label="Search"]')
        ->assertSee('Pages')
        ->type('[cmdk-input]', 'billing')
        ->wait(1)
        ->assertSee('Billing API')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('projects.show', $project->slug, false))
        ->assertNoJavaScriptErrors();

    // ⌘K / Ctrl+K reopens it. A server record never becomes recent (only pages do), so the
    // next account on this browser cannot see its name.
    $page->keys('#main-content', 'ControlOrMeta+k')
        ->assertDontSee('Recent')
        ->assertDontSeeIn('[role="dialog"]', 'Billing API')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('lists the Settings sub-pages from the settings menu and opens one', function (string $scheme) {
    $user = User::factory()->create()->assignRole(RoleEnum::Reader->value);
    $this->actingAs($user);

    $path = route('dashboard', absolute: false);
    ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'settings brow')
        ->assertSee('Browser sessions')
        ->assertSee('Settings › Account')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('browser-sessions.index', absolute: false))
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps record results out of Recent and clears it on sign-out, so the next account never sees them', function (string $scheme) {
    config(['session.driver' => 'database']);

    // One container serves the browser: forget the guard after each response so a sign-in takes effect.
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });

    $superAdmin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    // Admins may not list roles (RoleEnum::defaultPermissions()).
    $admin = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    $role = Role::query()->create(['name' => 'release-managers', 'guard_name' => 'web']);
    $login = route('login', absolute: false);
    $dashboard = route('dashboard', absolute: false);

    $page = ($scheme === 'dark' ? visit($login)->inDarkMode() : visit($login)->inLightMode())
        ->type('email', $superAdmin->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard)
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'release')
        ->wait(1)
        ->assertSee('release-managers')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('roles.edit', $role->id, false))
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'settings brow')
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('browser-sessions.index', absolute: false))
        ->keys('#main-content', 'ControlOrMeta+k')
        ->assertSee('Recent')
        ->assertDontSeeIn('[role="dialog"]', 'release-managers')
        ->keys('[cmdk-input]', 'Escape')
        ->navigate($dashboard)
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs($login);

    expect($page->script("() => Object.keys(localStorage).filter((key) => key.startsWith('excubia.palette.recent'))"))->toBe([]);

    $page->type('email', $admin->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPathIs($dashboard)
        ->keys('#main-content', 'ControlOrMeta+k')
        ->assertDontSee('Recent')
        ->assertDontSeeIn('[role="dialog"]', 'release-managers')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
