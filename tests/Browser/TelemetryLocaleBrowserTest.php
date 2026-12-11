<?php

declare(strict_types=1);

use App\Actions\StorePushedRuntimeAction;
use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Str;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('uses the UI locale for dashboard and exception counts with an English browser', function (string $locale) {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => $locale]), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $project->exceptionGroups()->firstOrFail()->forceFill(['count' => 12345])->save();

    foreach ([route('dashboard', absolute: false), route('projects.view', [$project, 'exceptions'], false)] as $path) {
        visit($path)->withLocale('en-US')
            ->assertScript('() => navigator.language', 'en-US')
            ->assertScript('() => document.documentElement.lang', $locale)
            ->assertSee('12.345')
            ->assertDontSee('12,345')
            ->assertNoJavaScriptErrors();
    }
})->with(['it', 'de']);

it('uses the UI locale for telemetry decimals and estimated AI spend with an English browser', function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => 'de']), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $project->forceFill(['ai_monthly_budget' => 1234.50])->save();
    RuntimeAggregate::query()->create([
        'project_id' => $project->id,
        'type' => 'cache',
        'bucket' => now()->startOfMinute(),
        'sample_rate' => 1,
        'dimension_key' => hash('sha256', 'cache-fixture'),
        'dimensions' => ['store' => 'redis', 'keyPrefix' => 'users'],
        'count' => 3,
        'error_count' => 0,
        'metrics' => ['hits' => 2, 'misses' => 1, 'writes' => 0, 'deletes' => 0],
    ]);

    visit(route('projects.view', [$project, 'runtime'], false))->withLocale('en-US')
        ->assertSee('66,7')
        ->assertDontSee('66.7')
        ->assertNoJavaScriptErrors();

    visit(route('projects.view', [$project, 'ai'], false))->withLocale('en-US')
        ->assertSee('1.234,50')
        ->assertSee('0,2865')
        ->assertDontSee('1,234.50')
        ->assertNoJavaScriptErrors();

    visit(route('projects.show', $project, false))->withLocale('en-US')
        ->assertSee('2.048,5')
        ->assertDontSee('2,048.5')
        ->assertNoJavaScriptErrors();

    $traffic = Project::factory()->create();
    $now = now();
    app(SettingsRepositoryService::class)->setMany(['runtime_retention_days' => 30]);
    $requests = ['type' => 'request', 'route' => 'home', 'method' => 'GET', 'statusClass' => '2xx', 'sampleRate' => 1, 'errorCount' => 0];
    app(StorePushedRuntimeAction::class)->execute($traffic, Str::uuid()->toString(), [
        [...$requests, 'bucket' => $now->subDay()->startOfHour()->toIso8601ZuluString(), 'count' => 105],
        [...$requests, 'bucket' => $now->subDays(15)->startOfHour()->toIso8601ZuluString(), 'count' => 100],
    ]);

    visit(route('dashboard', ['project' => $traffic->slug], false))->withLocale('en-US')
        ->assertSeeIn('[data-slot="card"]:has(a[href$="/runtime?period=14#runtime-routes"])', '+5,0')
        ->assertDontSee('+5.0%')
        ->assertNoJavaScriptErrors();
});
