<?php

declare(strict_types=1);

use App\Enums\FindingDismissalKindEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * The Findings tab as an inbox (#276): saved views with counts, and "Assign to me" for the
 * selected rows, after which "Assigned to me" lists them, in light and dark.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('assigns the selected findings to me and finds them under Assigned to me', function (string $scheme) {
    $admin = assignTestRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin']), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $project = seededA11yProject();

    $path = route('projects.view', [$project->slug, 'findings'], false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertPresent('button[aria-label^="Open "][aria-label$=", Saved views"]')
        ->click('tbody tr:first-child [role="checkbox"]')
        ->click('[data-test="bulk-assign-me"]')
        ->wait(1)
        ->assertNoJavaScriptErrors();

    expect($project->findings()->where('assigned_user_id', $admin->id)->count())->toBe(1);

    $page->click('button[aria-label$=", Saved views"]')
        ->click('[role="menuitem"]:has-text("Assigned to me")')
        ->wait(1)
        ->assertQueryStringHas('assigned', 'me')
        ->assertNoJavaScriptErrors();

    expect($page->script("() => document.querySelectorAll('tbody tr').length"))->toBe(1);
})->with(['light', 'dark']);

it('classifies a dismissal from the finding drawer and filters by its kind', function (string $scheme) {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $project = seededA11yProject();
    $finding = $project->findings()->where('check_id', 'composer-audit')->sole();
    $path = route('projects.view', [$project->slug, 'findings'], false);

    $page = $scheme === 'dark'
        ? visit($path.'?finding='.$finding->fingerprint)->inDarkMode()
        : visit($path.'?finding='.$finding->fingerprint)->inLightMode();
    $dialog = '[role="dialog"]:has([data-slot="dialog-title"]:text-is("Dismiss this finding"))';
    $kind = $dialog.' [role="combobox"]';

    $page->click('button:text-is("Dismiss")')
        ->assertVisible($kind)
        ->fill($dialog.' textarea', 'The check matched the wrong package')
        ->click('button:text-is("Dismiss finding")')
        ->assertSeeIn($dialog, 'Choose a dismissal kind.')
        ->assertScript("() => document.activeElement.getAttribute('role')", 'combobox')
        ->keys($kind, 'Space')
        ->keys('[role="option"]:has-text("False positive")', 'Enter')
        ->click('button:text-is("Dismiss finding")')
        ->assertSee('Remove dismissal')
        ->assertSeeIn('[data-slot="drawer-content"] ol', 'False positive')
        ->assertNoJavaScriptErrors();

    expect($finding->fresh()->dismissed_kind)->toBe(FindingDismissalKindEnum::FalsePositive);

    $page->click('[data-test="drawer-close"]')
        ->click('button:has-text("Filters")')
        ->click('[role="option"]:has-text("Dismissal kind")')
        ->click('[role="option"]:has-text("False positive")')
        ->assertQueryStringHas('status', 'dismissed')
        ->assertQueryStringHas('dismissal_kind', 'false_positive')
        ->assertVisible('tbody tr:has-text("guzzlehttp/guzzle")')
        ->assertScript("() => document.querySelectorAll('tbody tr').length", 1)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('pages through the findings and searches all of them, not only the page', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $template = $project->findings()->where('check_id', 'composer-audit')->sole();
    foreach (range(1, 30) as $number) {
        $extra = $template->replicate(['public_id']);
        $extra->forceFill([
            'fingerprint' => hash('sha256', "vendor/{$number}"),
            'finding' => [...$template->finding, 'subject' => "vendor/package-{$number}", 'details' => []],
        ])->save();
    }

    $page = visit(route('projects.view', [$project->slug, 'findings'], false))
        ->assertScript("() => document.querySelectorAll('tbody tr').length", 20)
        ->click('button[aria-label="Go to page 2"]')
        ->assertQueryStringHas('page', '2');

    $page->fill('input[aria-label="Search findings…"]', 'vendor/package-1')
        ->assertQueryStringHas('search', 'vendor/package-1')
        ->assertQueryStringMissing('page')
        // package-1 and package-10 to package-19.
        ->assertScript("() => document.querySelectorAll('tbody tr').length", 11)
        ->assertNoJavaScriptErrors();
});
