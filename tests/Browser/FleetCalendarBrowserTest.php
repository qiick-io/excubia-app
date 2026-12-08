<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Str;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('keeps the calendar filters, URL and pinned columns usable', function (string $mode) {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));

    $project = Project::factory()->create(['name' => 'Storefront']);
    $group = ProjectGroup::query()->create(['name' => 'Commerce']);
    $project->projectGroups()->attach($group->id);
    $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'report' => [
            'project' => [
                'php' => ['version' => '8.2', 'securitySupportEndsOn' => now('UTC')->subDay()->toDateString()],
                'laravel' => ['version' => '13', 'securitySupportEndsOn' => now('UTC')->addDays(10)->toDateString()],
            ],
        ],
    ]);

    $page = visitA11y(route('fleet.view', 'eol', false), $mode)
        ->resize(1280, 900)
        ->assertSeeIn('tbody tr:first-child', 'PHP 8.2')
        ->assertSeeIn('tbody tr:first-child [data-pinned="left"]', 'Commerce')
        ->assertPresent('tbody tr:first-child [data-test="project-avatar"]')
        ->click('button[aria-label="All deadlines, Time range"]')
        ->click('Within 30 days')
        ->assertPresent('button[aria-label="Within 30 days, Time range"]')
        ->assertQueryStringHas('deadline', 'imminent')
        ->assertDontSee('PHP 8.2');

    $page->fill('[data-slot="filter-bar"] input[type="search"]', 'does not exist')
        ->waitForText('No results for these filters')
        ->assertQueryStringHas('search', 'does not exist')
        ->click('Clear all filters')
        ->waitForText('PHP 8.2')
        ->assertQueryStringMissing('search')
        ->assertQueryStringMissing('deadline')
        ->resize(390, 844)
        ->assertScript(<<<'JS'
            () => {
                const panel = document.querySelector('[data-slot="table-panel-scroll"]');
                const name = panel.querySelector('tbody [data-pinned="left"]');
                const actions = panel.querySelector('tbody [data-pinned="right"]');
                panel.scrollLeft = panel.scrollWidth;
                const bounds = panel.getBoundingClientRect();

                return panel.scrollLeft > 0
                    && Math.abs(name.getBoundingClientRect().left - bounds.left) < 2
                    && Math.abs(actions.getBoundingClientRect().right - bounds.right) < 2
                    && document.documentElement.scrollWidth === innerWidth;
            }
            JS, true)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows each project once while keeping its runtime rows together', function (string $mode) {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));

    foreach ([
        'alpha' => ['Alpha', ['2026-12-01', '2026-12-10', '2026-12-20']],
        'beta' => ['Beta', ['2026-12-02', '2026-12-03', '2026-12-04']],
    ] as $slug => [$name, $deadlines]) {
        Project::factory()->create([
            'name' => $name,
            'slug' => $slug,
        ])->healthReports()->create([
            'batch_id' => (string) Str::uuid(),
            'received_at' => now(),
            'generated_at' => now(),
            'report' => [
                'project' => [
                    'php' => ['version' => '8.3', 'securitySupportEndsOn' => $deadlines[0]],
                    'laravel' => ['version' => '13', 'securitySupportEndsOn' => $deadlines[1]],
                    'node' => ['version' => '22', 'securitySupportEndsOn' => $deadlines[2]],
                ],
            ],
        ]);
    }

    $page = visitA11y(route('fleet.view', 'eol', false), $mode)
        ->resize(1280, 900)
        ->assertScript(<<<'JS'
            () => {
                const rows = [...document.querySelectorAll('tbody tr')];
                const projectStarts = rows
                    .map((row) => row.querySelector('th[scope="row"] a'))
                    .filter(Boolean)
                    .map((link) => new URL(link.href).pathname.split('/').at(-1));

                return rows.length === 6
                    && projectStarts.join(',') === 'alpha,beta'
                    && rows.filter((row) => row.querySelector('[data-test="project-avatar"]')).length === 2
                    && rows.slice(1, 3).every((row) => row.querySelector('th[scope="row"] .sr-only'))
                    && rows.slice(4, 6).every((row) => row.querySelector('th[scope="row"] .sr-only'));
            }
            JS, true)
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: "eol-calendar-grouped-{$mode}");

    $page->page()->locator('[data-test="column-sort-deadline"]')->press('Enter');
    $page->page()->getByRole('menuitem', ['name' => 'Sort descending'])->press('Enter');

    $page->assertQueryStringHas('direction', 'desc')
        ->assertAttribute('thead th[aria-sort="descending"]', 'aria-sort', 'descending')
        ->assertScript(<<<'JS'
            () => {
                const rows = [...document.querySelectorAll('tbody tr')];
                const projectStarts = rows
                    .map((row) => row.querySelector('th[scope="row"] a'))
                    .filter(Boolean)
                    .map((link) => new URL(link.href).pathname.split('/').at(-1));

                return rows.length === 6 && projectStarts.join(',') === 'alpha,beta';
            }
            JS, true)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
