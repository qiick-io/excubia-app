<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\RuntimeAggregate;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
});

it('preserves the dashboard scope for the KPI drill-down links', function (): void {
    $project = seededA11yProject();
    $other = Project::factory()->create();
    $group = ProjectGroup::query()->create(['name' => 'Commerce']);
    $group->projects()->attach([$project->id, $other->id]);
    $scope = ['project' => $project->slug, 'group' => $group->public_id];
    $findings = route('projects.view', [$project->slug, 'findings', 'status' => 'open'], false);
    $exceptions = route('projects.view', [$project->slug, 'exceptions', 'status' => 'open', 'range' => 'all'], false);
    $risk = route('projects.index', [...$scope, 'severity' => 'high,critical'], false);
    $stale = route('projects.index', [...$scope, 'staleness' => 'stale'], false);
    $endOfSupport = route('fleet.view', ['eol', ...$scope, 'deadline' => 'near-or-ended'], false);
    $requests = route('projects.view', [$project->slug, 'runtime', 'period' => 90], false).'#runtime-routes';
    $dashboard = ['group' => $group->public_id, 'period' => 90];

    visit(route('dashboard', [...$dashboard, 'project' => $project->slug], false))
        ->assertPresent('section a[href="'.$findings.'"]')
        ->assertPresent('section a[href="'.$exceptions.'"]')
        ->assertPresent('section a[href="'.$risk.'"]')
        ->assertPresent('section a[href="'.$stale.'"]')
        ->assertPresent('section a[href="'.$endOfSupport.'"]')
        ->assertPresent('section a[href="'.$requests.'"]')
        ->assertNoJavaScriptErrors();

    visit(route('dashboard', $dashboard, false))
        ->assertNotPresent('section[aria-label^="Key metrics"] a[href="'.$findings.'"]')
        ->assertNotPresent('section a[href="'.$exceptions.'"]')
        ->assertNotPresent('section a[href="'.$requests.'"]');
});

it('keeps the selected period for project, runtime and AI drill-down links', function (): void {
    $project = seededA11yProject();
    $healthyRoute = RuntimeAggregate::query()->where('project_id', $project->id)->where('type', 'request')->sole()->replicate();
    $healthyRoute->forceFill([
        'dimension_key' => hash('sha256', 'checkout.index'),
        'dimensions' => ['route' => 'checkout.index', 'method' => 'GET', 'statusClass' => '2xx'],
        'error_count' => 0,
    ])->save();
    $scope = ['range' => '7d'];
    $overview = route('projects.show', [$project->slug, ...$scope], false);
    $runtime = route('projects.view', [$project->slug, 'runtime', ...$scope], false);
    $ai = route('projects.view', [$project->slug, 'ai', ...$scope], false);

    visit($overview)
        ->assertPresent('a[href="'.$overview.'&support=supported#report-runtimes"]')
        ->assertPresent('section[aria-label^="Key metrics"] a[href="'.$runtime.'#runtime-routes"]');

    $errors = 'a[href="'.$runtime.'&server_errors=1#runtime-routes"]';
    visit($runtime)
        ->assertSeeIn('#runtime-routes tbody', 'checkout.index')
        ->assertPresent('a[href="'.$runtime.'&route_sort=average_ms&route_direction=desc#runtime-routes"]')
        ->assertPresent('a[href="'.$runtime.'&route_sort=max_ms&route_direction=desc#runtime-routes"]')
        ->click('[data-slot="card"]:has('.$errors.')')
        ->assertQueryStringHas('range', '7d')
        ->assertQueryStringHas('server_errors', '1')
        ->assertFragmentIs('runtime-routes')
        ->assertSeeIn('#runtime-routes tbody', 'checkout.store')
        ->assertDontSee('checkout.index')
        ->assertNoJavaScriptErrors();

    visit($ai)
        ->assertScript(
            '() => Array.from(document.querySelectorAll(\'section[aria-label^="Key metrics"] a\')).map(link => link.getAttribute("href"))',
            array_fill(0, 3, $ai.'#ai-models'),
        )
        ->assertNoJavaScriptErrors();
});
