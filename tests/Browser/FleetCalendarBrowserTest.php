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
