<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\ExceptionGroup;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * The Exceptions tab as an inbox (#276): saved views with counts, `?exception=` opening a
 * group's drawer, and a bulk resolve of the selected rows, in light and dark.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('keeps the latest inbox filters when a visit outlasts the search debounce', function (string $scenario) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $resolved = $project->exceptionGroups()->firstOrFail()->replicate();
    $resolved->forceFill(['fingerprint' => hash('sha256', 'slow-inbox-fixture'), 'status' => 'resolved', 'class' => 'SettledOrder'])->save();

    $query = $scenario === 'clear' ? ['status' => 'resolved', 'search' => 'no-match'] : [];
    $page = visit(route('projects.view', [$project->slug, 'exceptions', ...$query], false));

    // Hold the response past the debounce and let a superseding visit cancel it.
    $page->script(<<<'JS'
        () => {
            window.XMLHttpRequest = class extends XMLHttpRequest {
                responseTimer;

                send(body) {
                    const onLoad = this.onload;
                    this.onload = (event) => {
                        this.responseTimer = window.setTimeout(() => onLoad?.call(this, event), 800);
                    };
                    super.send(body);
                }

                abort() {
                    window.clearTimeout(this.responseTimer);
                    super.abort();
                }
            };
        }
        JS);

    if ($scenario === 'clear') {
        // Clear all filters resets every filter to its default (Open) in one visit.
        $page->click('Clear all filters')
            ->assertVisible('tbody tr:has-text("RuntimeException")')
            ->assertQueryStringMissing('status')
            ->assertQueryStringMissing('search');
    } else {
        $page->click('button:has-text("Filters")')
            ->click('[role="option"]:has-text("Status")')
            ->click('[role="option"]:has-text("Resolved")')
            ->fill('input[aria-label="Search exceptions…"]', 'SettledOrder')
            ->wait(1.5)
            ->assertVisible('tbody tr:has-text("SettledOrder")')
            ->assertQueryStringHas('status', 'resolved')
            ->assertQueryStringHas('search', 'SettledOrder');
    }

    $page->assertNoJavaScriptErrors();
})->with(['clear', 'toggle']);

it('opens a group from its link and resolves the selection in bulk', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $group = ExceptionGroup::query()->where('project_id', $project->id)->firstOrFail();

    $path = route('projects.view', [$project->slug, 'exceptions', 'exception' => $group->public_id], false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertPresent('button[aria-label^="Unresolved "][aria-label$=", Saved views"]')
        ->assertSee('Stack')
        ->assertNoJavaScriptErrors();

    // Close the drawer, then select the row and resolve it from the selection bar.
    $page->keys('[role="dialog"]', 'Escape')
        ->wait(0.5)
        ->click('[aria-label="Select '.$group->class.'"]')
        ->assertSee('1 selected')
        ->click('[data-test="bulk-resolved"]')
        ->wait(1)
        ->assertNoJavaScriptErrors();

    expect($group->fresh()->status->value)->toBe('resolved');
})->with(['light', 'dark']);

it('changes the inbox status on the server and opens a linked group outside it', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $linkedGroup = $project->exceptionGroups()->firstOrFail();
    $resolved = $linkedGroup->replicate();
    $resolved->forceFill(['fingerprint' => hash('sha256', 'resolved-fixture'), 'status' => 'resolved', 'class' => 'SettledOrder'])->save();

    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertDontSee('SettledOrder')
        ->click('button:has-text("Filters")')
        ->click('[role="option"]:has-text("Status")')
        ->click('[role="option"]:has-text("Resolved")')
        ->assertSee('SettledOrder')
        ->assertPresent('[aria-label="Remove filter Status: Resolved"]')
        ->assertNoJavaScriptErrors();

    $linkedPath = route('projects.view', [$project->slug, 'exceptions', 'status' => 'resolved', 'exception' => $linkedGroup->public_id], false);
    ($scheme === 'dark' ? visit($linkedPath)->inDarkMode() : visit($linkedPath)->inLightMode())
        ->assertSee('Stack')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('filters by environment from the filter bar and clears the chips', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $production = $project->exceptionGroups()->firstOrFail();
    $staging = $production->replicate();
    $staging->forceFill(['fingerprint' => hash('sha256', 'staging-fixture'), 'environment' => 'staging', 'class' => 'StagingOnlyError'])->save();

    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertSee('StagingOnlyError')
        ->assertNotPresent('[role="group"][aria-label="Active filters"]')
        ->click('button:has-text("Filters")')
        ->click('[role="option"]:has-text("Environment")')
        ->click('[role="option"]:has-text("staging")')
        ->keys('[role="dialog"]', 'Escape')
        ->assertQueryStringHas('environment', 'staging')
        ->assertPresent('[aria-label="Remove filter Environment: staging"]')
        // Filters edited by hand match no saved view.
        ->assertPresent('button[aria-label="Custom, Saved views"]')
        ->assertDontSee($production->class)
        ->assertSee('StagingOnlyError');

    $page->click('[aria-label="Remove filter Environment: staging"]')
        ->assertQueryStringMissing('environment')
        ->assertNotPresent('[role="group"][aria-label="Active filters"]')
        ->assertSee($production->class)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('opens the exception drawer from the keyboard and closes on the first Escape', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $group = ExceptionGroup::query()->where('project_id', $project->id)->firstOrFail();

    // #424: the row was mouse-only. From the last header control, Tab lands on the first row.
    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    $page = $scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();
    $page->script("() => [...document.querySelectorAll('thead button, thead [role=\"checkbox\"]')].at(-1).focus()");
    $page->keys('thead :focus', 'Tab');

    expect($page->script("() => document.activeElement?.matches('tbody tr:first-child')"))->toBeTrue();

    $page->keys('tbody tr:first-child', 'Enter')
        ->assertVisible('[role="dialog"]')
        ->assertSeeIn('[role="dialog"]', $group->class)
        ->assertScript("() => document.activeElement?.matches('[role=dialog] [data-slot=drawer-title]')", true)
        ->keys(':focus', 'Escape')
        ->assertNotPresent('[role="dialog"]')
        ->assertScript("() => document.activeElement?.matches('tbody tr:first-child')", true)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('moves focus with j and k, so Enter opens the row they point at', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    $page = visit(route('projects.view', [$project->slug, 'exceptions'], false))
        ->keys('#main-content', 'j');

    expect($page->script("() => document.activeElement?.matches('tbody tr[data-active=\"true\"]')"))->toBeTrue();
});

it('keeps the filter bar on one row with the search first at narrow widths', function (int $width, string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->resize($width, 800)
        ->wait(0.5);

    $row = <<<'JS'
        () => {
            const bar = document.querySelector('[data-slot="filter-bar"]');
            const controls = [...bar.firstElementChild.children];
            const targets = [...bar.querySelectorAll('button, a, input')].filter((element) => element.offsetParent !== null);

            return {
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                isSearchFirst: controls[0].querySelector('input[type="search"]') !== null,
                searchWidth: controls[0].getBoundingClientRect().width,
                rowHeight: bar.firstElementChild.getBoundingClientRect().height,
                smallTargets: targets.filter((element) => {
                    const box = element.getBoundingClientRect();

                    return box.width < 24 || box.height < 24;
                }).length,
            };
        }
        JS;
    $layout = $page->script($row);

    // One row (32px controls), no page overflow, a usable search and 24px targets (WCAG 2.5.8).
    expect($layout['overflow'])->toBe(0)
        ->and($layout['isSearchFirst'])->toBeTrue()
        ->and($layout['searchWidth'])->toBeGreaterThan(150)
        ->and($layout['rowHeight'])->toBeLessThan(40)
        ->and($layout['smallTargets'])->toBe(0);

    // The keyboard goes from the search to the next control of the bar.
    $page->click('input[aria-label="Search exceptions…"]')
        ->keys('input[aria-label="Search exceptions…"]', 'Tab')
        ->assertScript('() => document.activeElement?.closest(\'[data-slot="filter-bar"]\') !== null', true);

    // The views moved into Filters on a narrow bar, or sit in the row on a wider one.
    if ($page->script('() => document.querySelector(\'button[aria-label$=", Saved views"]\') === null')) {
        $page->click('button:has-text("Filters")')
            ->click('[role="option"]:has-text("Saved views")')
            ->click('a:has-text("Assigned to me")');
    } else {
        $page->click('button[aria-label$=", Saved views"]')
            ->click('[role="menuitem"]:has-text("Assigned to me")');
    }

    $page->assertQueryStringHas('assigned', 'me')
        ->assertNoJavaScriptErrors();
})->with([320, 768])->with(['light', 'dark']);

it('closes the exception and finding drawers with a visible button on a phone', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $group = ExceptionGroup::query()->where('project_id', $project->id)->firstOrFail();

    // #454: full-screen drawers on a phone had no close control.
    visit(route('projects.view', [$project->slug, 'exceptions', 'exception' => $group->public_id], false))
        ->resize(390, 844)
        ->assertVisible('[role="dialog"] [data-test="drawer-close"]')
        ->click('[role="dialog"] [data-test="drawer-close"]')
        ->wait(1)
        ->assertNotPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();

    $page = visit(route('projects.view', [$project->slug, 'findings'], false))->resize(390, 844);
    // Pinning can change visual cell order; open via the stable subject control on the first row.
    $page->click('tbody tr:first-child [data-test="finding-subject"]')
        ->assertVisible('[role="dialog"] [data-test="drawer-close"]')
        ->click('[role="dialog"] [data-test="drawer-close"]')
        ->wait(1)
        ->assertNotPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();
});

/**
 * The bar the empty list keeps (app-ui `docs/list-page.md`, "Empty list"): the same row of
 * controls whatever the list holds, so nothing jumps and the time range can still be widened.
 *
 * @return array{controls: list<string>, disabled: list<string>, top: float}
 */
function filterBarRow(mixed $page): array
{
    return $page->script(<<<'JS'
        () => {
            const row = document.querySelector('[data-slot="filter-bar"]').firstElementChild;
            const controls = [...row.querySelectorAll('button, input')];
            // Counts change with the rows; the controls themselves must not.
            const name = (control) => (control.getAttribute('aria-label') ?? control.textContent.trim()).replace(/\d+/g, '#');

            return {
                controls: controls.map(name),
                disabled: controls.filter((control) => control.getAttribute('aria-disabled') === 'true').map(name),
                top: row.getBoundingClientRect().top,
            };
        }
        JS);
}

it('keeps the whole filter bar enabled when the time range has no exceptions', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    $withRows = filterBarRow(visit($path));

    // Only seen three days ago: outside "Last 24 hours", inside "Last 7 days".
    $project->exceptionGroups()->update(['last_seen_at' => now()->subDays(3)]);
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertSee('No results for these filters')
        ->assertSee('widen the time range');
    $empty = filterBarRow($page);

    expect($empty['controls'])->toBe($withRows['controls'])
        ->and($empty['disabled'])->toBe([])
        ->and($empty['top'])->toBe($withRows['top']);

    $page->click('button[aria-label$=", Time range"]')
        ->click('Last 7 days')
        ->assertSee('RuntimeException')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps the filter bar disabled in place before the first exception', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $path = route('projects.view', [$project->slug, 'exceptions'], false);
    $withRows = filterBarRow(visit($path));

    $project->exceptionGroups()->delete();
    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        ->assertSee('No exceptions')
        ->assertDontSee('No results for these filters');
    $firstUse = filterBarRow($page);

    expect($firstUse['controls'])->toBe($withRows['controls'])
        ->and($firstUse['disabled'])->toBe($withRows['controls'])
        ->and($firstUse['top'])->toBe($withRows['top']);

    // aria-disabled controls stay focusable but open nothing (Playwright will not click them).
    $page->script(<<<'JS'
        () => {
            const timeRange = document.querySelector('button[aria-label$=", Time range"]');
            timeRange.focus();
            timeRange.click();
        }
        JS);
    $page->keys('button[aria-label$=", Time range"]', 'Enter')
        ->assertNotPresent('[data-slot="popover-content"]')
        ->assertScript("() => document.activeElement?.matches('button[aria-label$=\", Time range\"]')", true)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
