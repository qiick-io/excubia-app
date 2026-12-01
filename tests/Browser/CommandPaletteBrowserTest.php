<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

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

    // ⌘K / Ctrl+K reopens it, and the project is now under Recent.
    $page->keys('#main-content', 'ControlOrMeta+k')
        ->assertSee('Recent')
        ->assertSee('Billing API')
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
