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

it('keeps readiness project rows reachable', function (int $width, int $height, string $verticalScroll, string $scheme): void {
    foreach (range(1, 24) as $index) {
        Project::factory()->create(['name' => 'Fleet project '.$index]);
    }

    $path = route('fleet.show', absolute: false);
    $page = $scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();

    $page->resize($width, $height)
        ->assertSeeIn('#fleet-readiness tbody', 'Shop')
        ->assertCount('#fleet-readiness tbody tr', 25)
        ->assertNoJavaScriptErrors();

    $layout = $page->script(<<<'JS'
        () => {
            const frame = document.querySelector('#main-content');
            const card = document.querySelector('#fleet-readiness');
            const pane = card.closest('[data-slot="page-layout-scroll"]');
            const tableScroller = card.querySelector('[data-slot="table-panel-scroll"]');
            const header = card.querySelector('thead');
            const rows = [...card.querySelectorAll('tbody tr')];
            const lastRow = rows.at(-1);
            const frameGap = frame.getBoundingClientRect().bottom - card.getBoundingClientRect().bottom;

            if (pane) {
                pane.scrollTop = pane.scrollHeight;
            }

            tableScroller.scrollTop = tableScroller.scrollHeight;

            const rowBounds = lastRow.getBoundingClientRect();
            const headerBounds = header.getBoundingClientRect();
            const tableTop = tableScroller.getBoundingClientRect().top + tableScroller.clientTop;
            const paneTop = pane?.getBoundingClientRect().top ?? frame.getBoundingClientRect().top;
            const paneBottom = pane ? paneTop + pane.clientHeight : frame.getBoundingClientRect().bottom;
            const cardBounds = card.getBoundingClientRect();

            return {
                frameGap,
                pageScroll: pane?.scrollTop ?? 0,
                tableScroll: tableScroller.scrollTop,
                headerOffset: headerBounds.top - tableTop,
                tableViewport: tableScroller.clientHeight,
                paneHeight: paneBottom - paneTop,
                rowHeight: rowBounds.height,
                hasNaturalRowHeights: rows.every(row => {
                    const height = row.getBoundingClientRect().height;
                    const firstCell = row.cells[0];
                    return height >= 40 && height <= 42
                        && firstCell.scrollHeight <= firstCell.clientHeight + 1;
                }),
                isLastRowUnclipped: rowBounds.top >= Math.max(0, headerBounds.bottom, paneTop, cardBounds.top) - 1
                    && rowBounds.bottom <= Math.min(window.innerHeight, paneBottom, cardBounds.bottom, tableTop + tableScroller.clientHeight) + 1,
            };
        }
    JS);

    $diagnostic = sprintf('%dx%d %s %s', $width, $height, $scheme, json_encode($layout));

    if ($verticalScroll === 'table') {
        // Allow for PageLayout's 16px padding and the frame border.
        expect($layout['frameGap'])->toBeBetween(0, 24, $diagnostic);
    }

    expect($layout['pageScroll'] > 0)->toBe($verticalScroll !== 'table', $diagnostic);
    expect($layout['tableScroll'] > 0)->toBe($verticalScroll !== 'page', $diagnostic);

    if ($verticalScroll !== 'page') {
        expect($layout['tableViewport'])->toBeLessThanOrEqual($layout['paneHeight'], $diagnostic);
        expect(abs($layout['headerOffset']))->toBeLessThanOrEqual(1, $diagnostic);
    }

    expect($layout['hasNaturalRowHeights'])->toBeTrue($diagnostic);
    expect($layout['isLastRowUnclipped'])->toBeTrue($diagnostic);
})->with([
    'desktop' => [1440, 900, 'table'],
    'short desktop' => [1440, 420, 'both'],
    'phone' => [400, 800, 'page'],
    'short phone' => [400, 667, 'page'],
])->with(['light', 'dark']);
