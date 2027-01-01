<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;

/**
 * Internally scrolling runtime cards keep a sticky header while the body scrolls
 * (app-ui docs/dashboard.md). Routes uses DataTable isEmbedded inside CardTableScroll;
 * Slow queries and Servers use Table inside CardTableScroll.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2026-11-05 12:30:00');
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
});

/**
 * Enough request, slow-query and server rows to overflow CardTableScroll max-h-80.
 */
function stickyHeaderRuntimeProject(): Project
{
    $project = Project::factory()->create([
        'name' => 'Sticky Runtime',
        'slug' => 'sticky-runtime',
    ]);
    $bucket = '2026-11-05 11:58:00';

    for ($index = 0; $index < 40; $index++) {
        $route = 'routes.item-'.$index;
        RuntimeAggregate::query()->create([
            'project_id' => $project->id,
            'type' => 'request',
            'bucket' => $bucket,
            'sample_rate' => 1,
            'dimension_key' => hash('sha256', $route),
            'dimensions' => [
                'route' => $route,
                'method' => 'GET',
                'statusClass' => '2xx',
            ],
            'release' => null,
            'count' => 10 + $index,
            'error_count' => 0,
            'total_ms' => 1000 + ($index * 10),
            'max_ms' => 100 + $index,
            'metrics' => null,
            'histogram' => null,
        ]);

        RuntimeAggregate::query()->create([
            'project_id' => $project->id,
            'type' => 'slowQuery',
            'bucket' => $bucket,
            'sample_rate' => 1,
            'dimension_key' => hash('sha256', 'slow-'.$index),
            'dimensions' => [
                'sql' => 'select * from items where id = '.$index,
                'connection' => 'mysql',
            ],
            'release' => null,
            'count' => 5,
            'error_count' => 0,
            'total_ms' => 500 + $index,
            'max_ms' => 200 + $index,
            'metrics' => null,
            'histogram' => null,
        ]);

        $server = 'web-'.$index;
        RuntimeAggregate::query()->create([
            'project_id' => $project->id,
            'type' => 'server',
            'bucket' => $bucket,
            'sample_rate' => 1,
            'dimension_key' => hash('sha256', $server),
            'dimensions' => [
                'server' => $server,
            ],
            'release' => null,
            'count' => 1,
            'error_count' => 0,
            'total_ms' => null,
            'max_ms' => null,
            'metrics' => [
                'loadAverage1' => 0.1,
                'loadAverage5' => 0.2,
                'loadAverage15' => 0.3,
                'cpuCores' => 4,
                'cpuLimit' => null,
                'memoryUsedMb' => 1000,
                'memoryTotalMb' => 4096,
                'diskUsedGb' => 20,
                'diskTotalGb' => 80,
                'isContainer' => false,
            ],
            'histogram' => null,
        ]);
    }

    return $project;
}

/**
 * Scrolls every CardTableScroll on the page and reports sticky-header results.
 *
 * @return list<array{label: string, scrolled: bool, headerPinned: bool, firstRowMoved: bool}>
 */
function stickyHeaderScrollResults(mixed $page): array
{
    return $page->script(<<<'JS'
        () => {
            return Array.from(document.querySelectorAll('[data-slot="card-table-scroll"]')).map((scrollBox) => {
                const card = scrollBox.closest('[data-slot="card"]');
                const label = card?.querySelector('[data-slot="card-title"]')?.textContent?.trim() ?? '';
                const thead = scrollBox.querySelector('thead');
                const firstBodyCell = scrollBox.querySelector('tbody tr td');

                if (!thead || !firstBodyCell) {
                    return { label, scrolled: false, headerPinned: false, firstRowMoved: false };
                }

                const beforeHeader = thead.getBoundingClientRect().top;
                const beforeRow = firstBodyCell.getBoundingClientRect().top;
                scrollBox.scrollTop = scrollBox.scrollHeight;
                const afterHeader = thead.getBoundingClientRect().top;
                const afterRow = firstBodyCell.getBoundingClientRect().top;
                const boxTop = scrollBox.getBoundingClientRect().top;

                return {
                    label,
                    scrolled: scrollBox.scrollTop > 0,
                    headerPinned: Math.abs(afterHeader - beforeHeader) < 2
                        && afterHeader >= boxTop - 1
                        && afterHeader <= boxTop + thead.getBoundingClientRect().height + 1,
                    firstRowMoved: afterRow < beforeRow - 8,
                };
            });
        }
        JS);
}

it('keeps Routes, Slow queries and Servers headers sticky while their bodies scroll', function (string $scheme): void {
    $project = stickyHeaderRuntimeProject();
    $path = route('projects.view', ['project' => $project->slug, 'view' => 'runtime'], false);
    $page = $scheme === 'dark'
        ? visit($path)->inDarkMode()
        : visit($path)->inLightMode();

    // Sorted by count desc: the highest index is visible; the lowest is below the scroll fold.
    $page->assertSeeIn('#runtime-routes', 'routes.item-39')
        ->assertSee('Slow queries')
        ->assertSee('web-0')->assertDontSee('web-39')
        ->assertNoJavaScriptErrors();

    $results = collect(stickyHeaderScrollResults($page));
    $routes = $results->firstWhere('label', 'Routes');
    $slowQueries = $results->firstWhere('label', 'Slow queries');
    $servers = $results->firstWhere('label', 'Servers');

    expect($routes)->not->toBeNull()
        ->and($routes['scrolled'])->toBeTrue()
        ->and($routes['headerPinned'])->toBeTrue()
        ->and($routes['firstRowMoved'])->toBeTrue()
        ->and($slowQueries)->not->toBeNull()
        ->and($slowQueries['scrolled'])->toBeTrue()
        ->and($slowQueries['headerPinned'])->toBeTrue()
        ->and($slowQueries['firstRowMoved'])->toBeTrue()
        ->and($servers)->not->toBeNull()
        ->and($servers['scrolled'])->toBeTrue()
        ->and($servers['headerPinned'])->toBeTrue()
        ->and($servers['firstRowMoved'])->toBeTrue();
})->with(['light', 'dark']);
