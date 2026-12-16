<?php

declare(strict_types=1);

use App\Actions\SyncFindingLifecycleAction;
use App\Enums\RoleEnum;
use App\Enums\SeverityEnum;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Str;

/**
 * Fleet upgrade readiness (#290): the blocking packages of a project stay on one line as a count
 * and the first package, and the full list (name, version, pre-release note) opens from the
 * keyboard in the table-cell-details popover, in light and dark.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $blocker = fn (string $package, string $version, string $status): array => [
        'checkId' => 'laravel-next-blocker',
        'severity' => $status === 'fail' ? 'medium' : 'low',
        'status' => $status,
        'subject' => $package,
        'message' => $package.' does not allow Laravel 14.',
        'fixHint' => 'Wait for a release that allows Laravel 14.',
        'details' => ['package' => $package, 'lockedVersion' => $version, 'targetMajor' => 14],
    ];

    $project = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    $report = $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'worst_severity' => SeverityEnum::Medium,
        'medium_count' => 2,
        'report' => [
            'schemaVersion' => 1,
            'project' => ['laravel' => ['version' => '13.2.0']],
            'checks' => [[
                'checkId' => 'laravel-next-blocker', 'name' => 'Laravel next major blockers', 'status' => 'fail',
                'findings' => [
                    $blocker('larastan/larastan', '3.4.0', 'fail'),
                    $blocker('spatie/laravel-ray', '1.40.0', 'fail'),
                    $blocker('acme/beta-only', '2.0.0', 'warn'),
                ],
            ]],
        ],
    ]);
    $project->forceFill(['last_report_at' => now()])->save();
    app(SyncFindingLifecycleAction::class)->execute($project, $report);
});

it('shows the blocking packages as a count and opens the list from the keyboard', function (string $scheme) {
    $path = route('fleet.show', absolute: false);
    $trigger = 'button[aria-label="Show 3 packages blocking the upgrade"]';

    $page = ($scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode())
        // The key numbers row (#468): four tiles from the readiness rows.
        ->assertSee('Ready for the next major')
        ->assertSee('Laravel 14: 0 of 1')
        ->assertSee('larastan/larastan blocks 1 project')
        ->assertSee('3 packages · larastan/larastan +2')
        ->assertDontSee('spatie/laravel-ray')
        ->assertNoJavaScriptErrors();

    // Tab from the project link reaches the details button: nothing else sits in between.
    $page->script("() => document.querySelector('td a[href$=\"/projects/shop\"]').focus()");
    $page->keys('td a[href$="/projects/shop"]', 'Tab');
    expect($page->script("() => document.activeElement.getAttribute('aria-label')"))->toBe('Show 3 packages blocking the upgrade');

    $page->keys($trigger, 'Enter')
        ->assertSee('Blocking packages')
        ->assertSee('spatie/laravel-ray 1.40.0')
        ->assertSee('acme/beta-only 2.0.0 · Pre-release only')
        ->assertNoJavaScriptErrors();

    // Escape closes the popover and gives the focus back to the button.
    $page->keys('[data-slot="popover-content"]', 'Escape')
        ->assertDontSee('spatie/laravel-ray');
    expect($page->script("() => document.activeElement.getAttribute('aria-label')"))->toBe('Show 3 packages blocking the upgrade');
})->with(['light', 'dark']);

it('links the ready, blocked and plan tiles to filters on the readiness table', function (): void {
    Project::factory()->create(['name' => 'Unreported project']);
    $path = route('fleet.show', absolute: false);
    $blocked = 'a[href="'.$path.'?status=blocked#fleet-readiness"]';

    visit($path)
        ->assertPresent('a[href="'.$path.'?status=ready#fleet-readiness"]')
        ->assertPresent('a[href="'.$path.'?plan=1#fleet-readiness"]')
        ->assertSeeIn('#fleet-readiness tbody', 'Unreported project')
        ->click('[data-slot="card"]:has('.$blocked.')')
        ->assertQueryStringHas('status', 'blocked')
        ->assertFragmentIs('fleet-readiness')
        ->assertSeeIn('#fleet-readiness tbody', 'Shop')
        ->assertDontSeeIn('#fleet-readiness tbody', 'Unreported project');
});

/**
 * The Projects card fills the remaining viewport under the KPI tiles; TablePanel scrolls
 * inside it. Without that height chain, DataTable's flex-1 + overflow-hidden clipped rows.
 */
it('keeps readiness project rows at their natural height inside a filling card', function (string $scheme): void {
    foreach (range(1, 8) as $index) {
        Project::factory()->create([
            'name' => 'Fleet project '.$index,
            'slug' => 'fleet-project-'.$index,
        ]);
    }

    $path = route('fleet.show', absolute: false);
    $page = $scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();

    $page->resize(1440, 900)
        ->assertSeeIn('#fleet-readiness tbody', 'Shop')
        ->assertSeeIn('#fleet-readiness tbody', 'Fleet project 1')
        ->assertNoJavaScriptErrors();

    $desktopLayout = $page->script(<<<'JS'
        () => {
            const card = document.querySelector('#fleet-readiness');
            const scroller = card?.querySelector('[data-slot="table-panel-scroll"]');
            const row = card?.querySelector('tbody tr');
            const cell = row?.querySelector('td');

            if (!card || !scroller || !row || !cell) {
                return { ok: false, reason: 'missing-nodes' };
            }

            const rowRect = row.getBoundingClientRect();
            const cardRect = card.getBoundingClientRect();
            const isRowInsideCard = rowRect.top >= cardRect.top - 1
                && rowRect.bottom <= cardRect.bottom + 1;
            // list-page.md: one row is 41px; clipped cells have scrollHeight > clientHeight.
            const hasNaturalRowHeight = row.clientHeight >= 40
                && cell.scrollHeight <= cell.clientHeight + 1;
            // Desktop: the card fills the remaining framed area under the KPI row.
            const cardFillsViewport = card.clientHeight >= 280
                && scroller.clientHeight >= row.clientHeight * 2;

            return {
                ok: isRowInsideCard && hasNaturalRowHeight && cardFillsViewport,
                rowHeight: row.clientHeight,
                scrollerHeight: scroller.clientHeight,
                cardHeight: card.clientHeight,
                reason: isRowInsideCard
                    ? (hasNaturalRowHeight ? (cardFillsViewport ? null : 'card-too-short') : 'row-clipped')
                    : 'row-outside-card',
            };
        }
    JS);

    expect($desktopLayout['ok'] ?? false)->toBeTrue('desktop layout: '.json_encode($desktopLayout));

    $page->resize(400, 800);

    $narrowLayout = $page->script(<<<'JS'
        () => {
            const row = document.querySelector('#fleet-readiness tbody tr');
            const cell = row?.querySelector('td');

            if (!row || !cell) {
                return { ok: false, reason: 'missing-nodes' };
            }

            return {
                ok: row.clientHeight >= 40 && cell.scrollHeight <= cell.clientHeight + 1,
                rowHeight: row.clientHeight,
            };
        }
    JS);

    expect($narrowLayout['ok'] ?? false)->toBeTrue('narrow layout: '.json_encode($narrowLayout));
})->with(['light', 'dark']);
