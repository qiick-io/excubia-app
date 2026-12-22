<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';
require_once __DIR__.'/BrowserIdentityConfirmation.php';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('exposes the login title once as a heading', function (string $mode): void {
    visitA11y('/login', $mode)
        ->assertSeeIn('#main-content h1', 'Log in to your account')
        ->assertMissing('a:has-text("Log in to your account")')
        ->assertMissing('a[aria-label="Log in to your account"]');
})->with(['light', 'dark']);

it('names the password visibility action and changes it when toggled', function (string $mode): void {
    visitA11y('/login', $mode)
        ->assertAttribute('#password', 'type', 'password')
        ->keys('button[aria-label="Show password"]', 'Enter')
        ->assertAttribute('#password', 'type', 'text')
        ->keys('button[aria-label="Hide password"]', 'Enter')
        ->assertAttribute('#password', 'type', 'password')
        ->assertVisible('button[aria-label="Show password"]');
})->with(['light', 'dark']);

it('shows a truncated long project name and reveals the full name on both lists', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $name = str_repeat('VeryLongProjectName', 8);
    $project = Project::factory()->create(['name' => $name, 'slug' => 'long-name']);
    $href = route('projects.show', $project, false);
    $selector = 'tbody a[href$="'.$href.'"] span.truncate';
    $quotedSelector = json_encode($selector, JSON_THROW_ON_ERROR);

    foreach (['dashboard', 'projects.index'] as $routeName) {
        visitA11y(route($routeName, absolute: false), $mode)
            ->resize(390, 844)
            ->assertVisible($selector)
            ->assertScript(<<<JS
                () => {
                    const name = document.querySelector({$quotedSelector});
                    return name.clientWidth > 0 && name.clientWidth < name.scrollWidth;
                }
                JS, true)
            ->hover($selector)
            ->assertSeeIn('[role="tooltip"]', $name);
    }
})->with(['light', 'dark']);

it('keeps the pin and management targets tappable with all project actions available', function (string $mode): void {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = Project::factory()->create(['name' => 'Billing API']);
    app(RotateProjectTokenAction::class)->execute($project);

    visitA11y(route('projects.index', absolute: false), $mode)
        ->resize(390, 844)
        ->assertVisible('button[aria-label="Actions for Billing API"]')
        ->assertScript(<<<'JS'
            () => {
                const buttons = [...document.querySelectorAll('tbody [role="group"] button')];
                return buttons.length === 2 && buttons.every(button => {
                    const { x, y, width, height } = button.getBoundingClientRect();
                    const hit = document.elementFromPoint(x + width / 2, y + height / 2);
                    return width >= 24 && height >= 24 && button.contains(hit);
                });
            }
            JS, true)
        ->click('button[aria-label="Actions for Billing API"]')
        ->assertSeeIn('[role="menu"]', 'Edit project')
        ->assertSeeIn('[role="menu"]', 'New push token')
        ->assertSeeIn('[role="menu"]', 'Revoke push token')
        ->click('[role="menuitem"]:has-text("Delete")')
        ->waitForText('Confirm it’s you')
        ->assertSeeIn('[role="alertdialog"]', 'Permanently delete Billing API')
        ->click('[role="alertdialog"] button:text-is("Cancel")')
        ->assertVisible('button[aria-label="Actions for Billing API"]:focus');
})->with(['light', 'dark']);

it('asks for fresh confirmation if the project is renamed while the dialog is open', function (string $mode): void {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = Project::factory()->create(['name' => 'Billing API']);
    $typedName = '[role="alertdialog"] input[autocomplete="off"]';

    $page = visitA11y(route('projects.index', absolute: false), $mode)
        ->click('button[aria-label="Actions for Billing API"]')
        ->click('[role="menuitem"]:has-text("Delete")')
        ->waitForText('Confirm it’s you')
        ->assertSeeIn('[role="alertdialog"]', 'Permanently delete Billing API')
        ->fill($typedName, 'Billing API');

    $project->update(['name' => 'Billing API Renamed']);

    confirmBrowserIdentity($page)
        ->waitForText('Permanently delete Billing API Renamed')
        ->assertSeeIn('[role="alertdialog"]', 'Confirm it’s you')
        ->assertValue($typedName, '');
    expect($project->fresh()?->name)->toBe('Billing API Renamed');

    $page->click('[role="alertdialog"] button:text-is("Cancel")')->assertMissing('[role="alertdialog"]');
    expect(Project::query()->whereKey($project->id)->exists())->toBeTrue();
})->with(['light', 'dark']);

it('opens and closes the new project drawer from the create deep link', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visitA11y('/projects/create', $mode)
        ->assertPathIs('/projects')
        ->assertSeeIn('[role="dialog"]', 'New project')
        ->assertEnabled('[role="dialog"] #project_name')
        ->press('Cancel')
        ->assertMissing('[role="dialog"]')
        ->assertScript('() => document.activeElement?.id', 'main-content')
        ->press('New project')
        ->assertSeeIn('[role="dialog"]', 'New project');
})->with(['light', 'dark']);

it('keeps Projects a direct keyboard link and puts shortcuts in their own collapsed menu', function (string $mode): void {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $project = Project::factory()->create(['name' => 'Billing API']);
    $admin->pinnedProjects()->attach($project->id, ['position' => 0]);

    $page = visitA11y(route('dashboard', absolute: false), $mode)
        ->keys('a[href="#main-content"]', 'Enter')
        ->assertScript('() => document.activeElement?.id', 'main-content')
        ->assertPresent('[data-slot="sidebar"][data-state="expanded"]')
        ->click('[data-sidebar="trigger"]')
        ->assertPresent('[data-slot="sidebar"][data-state="collapsed"]')
        ->keys('button:has-text("Project shortcuts")', 'Enter')
        ->assertSeeIn('[role="menu"]', 'Billing API')
        ->assertSeeIn('[role="menu"]', 'View all');

    $page->keys('[role="menu"]', 'Escape')
        ->keys('nav a[href$="/projects"]:has-text("Projects")', 'Enter')
        ->assertPathIs('/projects');
})->with(['light', 'dark']);

it('describes the configuration empty state without assuming projects passed checks', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    Project::factory()->create();

    visitA11y(route('dashboard', absolute: false), $mode)
        ->assertSee('No configuration findings')
        ->assertSee('Findings appear when a project reports configuration warnings or failures.');
})->with(['light', 'dark']);
