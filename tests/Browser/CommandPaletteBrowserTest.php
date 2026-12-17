<?php

declare(strict_types=1);

use App\Actions\SyncFindingLifecycleAction;
use App\Enums\RoleEnum;
use App\Enums\SeverityEnum;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * The command palette (#274): opened from the header or with ⌘K / Ctrl+K, it finds a project
 * through the server search and opens it, and every Settings page from the menus, in light and
 * dark.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('opens from the header, finds a project and navigates to it', function (string $scheme) {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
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

it('shows only the current header tooltip as keyboard focus moves', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));

    $path = route('dashboard', absolute: false);
    $page = $scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();
    $sidebarTrigger = '[data-sidebar="trigger"]';
    $searchTrigger = 'button[aria-label="Search"]';
    $tooltip = '[data-slot="tooltip-content"]';

    $page->script(<<<'JS'
        () => {
            // Record even brief overlaps that may disappear before the next browser assertion.
            const observer = new MutationObserver(() => {
                const visibleTooltips = [...document.querySelectorAll('[data-slot="tooltip-content"]')]
                    .filter((tooltip) => tooltip.checkVisibility());
                if (visibleTooltips.length > 1) {
                    document.body.dataset.hasOverlappingTooltips = 'true';
                    observer.disconnect();
                }
            });
            observer.observe(document.body, {
                subtree: true,
                childList: true,
                attributes: true,
                attributeFilter: ['data-state'],
            });
            document.querySelector('[data-sidebar="trigger"]').focus();
        }
        JS);

    $page->assertScript("() => document.activeElement?.getAttribute('data-sidebar') === 'trigger'")
        ->assertSeeIn($tooltip, 'Collapse sidebar')
        ->keys($sidebarTrigger, 'Tab')
        ->assertScript("() => document.activeElement?.getAttribute('aria-label') === 'Search'")
        ->assertSeeIn($tooltip.'[data-state="instant-open"]', 'Search')
        ->keys($searchTrigger, 'Escape')
        ->assertScript("() => document.activeElement?.getAttribute('aria-label') === 'Search'")
        ->assertMissing($tooltip.':not([data-state="closed"])')
        ->assertScript('() => document.body.dataset.hasOverlappingTooltips === undefined');
})->with(['light', 'dark']);

it('lists the Settings sub-pages from the settings menu and opens one', function (string $scheme) {
    $user = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    signInForConfirmation($this, $user);

    $path = route('dashboard', absolute: false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', 'settings sess')
        ->assertSee('Sessions')
        ->assertSee('Settings › Account')
        ->keys('[cmdk-input]', 'Enter');
    confirmBrowserIdentity($page)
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

    $superAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    // Admins may not list roles (RoleEnum::defaultPermissions()).
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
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
        ->type('[cmdk-input]', 'settings sess')
        ->keys('[cmdk-input]', 'Enter');
    confirmBrowserIdentity($page)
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

it('opens a found finding in its drawer, from a current report and from a legacy one without fingerprints', function (string $subject, bool $hasReportFingerprint, string $scheme) {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $project = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    $finding = ['checkId' => 'composer-audit', 'severity' => 'high', 'status' => 'fail', 'subject' => $subject, 'message' => 'Known vulnerability', 'fixHint' => "composer update {$subject}"];
    $report = $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'worst_severity' => SeverityEnum::High,
        'high_count' => 1,
        'report' => ['checks' => [[
            'checkId' => 'composer-audit',
            'name' => 'Composer audit',
            'status' => 'fail',
            // excubia-core 1.0 sends the fingerprint; older reports leave Excubia to compute it.
            'findings' => [$hasReportFingerprint ? [...$finding, 'fingerprint' => hash('sha256', "core:{$subject}")] : $finding],
        ]]],
    ]);
    $project->forceFill(['last_report_at' => now()])->save();
    app(SyncFindingLifecycleAction::class)->execute($project, $report);

    $path = route('dashboard', absolute: false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->keys('#main-content', 'ControlOrMeta+k')
        ->type('[cmdk-input]', $subject)
        ->wait(1)
        ->keys('[cmdk-input]', 'Enter')
        ->wait(1)
        ->assertPathIs(route('projects.view', ['project' => 'shop', 'view' => 'findings'], false))
        ->assertNoJavaScriptErrors();

    // The finding's drawer is open: an open drawer's content holds the finding's subject.
    expect($page->script("() => [...document.querySelectorAll('[data-slot=\"drawer-content\"][data-state=\"open\"]')].some((drawer) => drawer.textContent.includes('{$subject}'))"))->toBeTrue();
})->with([
    'current report' => ['acme/current-package', true],
    'legacy report' => ['acme/legacy-package', false],
])->with(['light', 'dark']);
