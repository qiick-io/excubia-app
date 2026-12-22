<?php

declare(strict_types=1);

use App\Actions\RecordActivityPurgeAction;
use App\Data\ActivityPurgeResultData;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

uses(WithConsoleEvents::class);

/**
 * Activity log retention (Settings → General): the saved policy, its limits, and the purge of
 * qiick/laravel-audit that applies it. Access to the form is covered with every other settings
 * page in ProjectSettingsTest.
 */
beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
    // The purge requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
});

function retentionManager(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function retentionPayload(array $overrides = []): array
{
    return [
        'reports_kept_per_project' => 10, 'stale_after_hours' => 12, 'pennant_stale_after_days' => 30,
        'runtime_retention_days' => 14, 'exceptions_retention_days' => 90,
        'activity_keep_latest' => 500, 'activity_retention_days' => 400, 'activity_max_rows' => 20000,
        ...$overrides,
    ];
}

function agedActivity(string $description, int $ageDays, string $logName = 'default'): void
{
    activity()->useLog($logName)->log($description);
    // Rows are write-once through the model: age them with the query builder.
    DB::table('activity_log')->where('description', $description)->update(['created_at' => now()->subDays($ageDays)]);
}

it('saves the policy and records each change with its value', function (): void {
    $manager = retentionManager();

    $this->actingAs($manager)->put(route('project.update'), retentionPayload())
        ->assertSessionHasNoErrors()->assertRedirect(route('project.edit'));

    $settings = app(SettingsRepositoryService::class);
    expect($settings->activityKeepLatest())->toBe(500)
        ->and($settings->activityRetentionDays())->toBe(400)
        ->and($settings->activityMaxRows())->toBe(20000);

    $change = Activity::query()->where('log_name', 'settings')->where('properties->setting->key', 'activity_retention_days')->sole();
    expect($change->causer_id)->toBe((string) $manager->id)
        ->and($change->attribute_changes['attributes']['activity_retention_days'])->toBe(400);

    $this->put(route('project.update'), retentionPayload(['activity_keep_latest' => 0, 'activity_max_rows' => '']))
        ->assertSessionHasNoErrors();
    expect($settings->activityKeepLatest())->toBe(0)->and($settings->activityMaxRows())->toBeNull();
});

it('refuses values outside the bounds of the package', function (string $field, mixed $value): void {
    $this->actingAs(retentionManager())->put(route('project.update'), retentionPayload([$field => $value]))
        ->assertSessionHasErrors([$field]);
})->with([
    ['activity_keep_latest', -1],
    ['activity_keep_latest', ''],
    ['activity_retention_days', 364],
    ['activity_retention_days', 365001],
    ['activity_max_rows', 0],
]);

it('refuses a user without can-manage-project-settings', function (): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Admin->value))
        ->put(route('project.update'), retentionPayload())->assertForbidden();

    expect(app(SettingsRepositoryService::class)->activityRetentionDays())->toBe(365);
});

it('purges with the saved policy: maximum age, newest entries, security floor and legal holds', function (): void {
    Date::setTestNow('2026-12-22 12:00:00');
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 1, 'activity_retention_days' => 500]);

    foreach (['default', 'auth'] as $logName) {
        agedActivity("{$logName} newest", 1, $logName);
        agedActivity("{$logName} 450 days", 450, $logName);
        agedActivity("{$logName} 600 days", 600, $logName);
        agedActivity("{$logName} 800 days", 800, $logName);
    }
    agedActivity('only entry of its log', 900, 'ai');
    agedActivity('held', 900);
    DB::table('activity_log')->where('description', 'held')->update(['retain_until' => now()->addYear()]);

    $this->artisan('audit:prune')->expectsOutputToContain('Purged 2 general rows and 1 security rows.')->assertSuccessful();

    expect(Activity::query()->whereIn('log_name', ['default', 'auth', 'ai'])->where('description', '!=', 'created')->orderBy('id')->pluck('description')->all())->toBe([
        'default newest', 'default 450 days', 'auth newest', 'auth 450 days', 'auth 600 days', 'only entry of its log', 'held',
    ]);
});

it('passes the maximum entries to the purge', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => 1]);
    agedActivity('first', 1);
    agedActivity('second', 1);

    // A dry run: a capped live purge refuses to run inside the transaction of this test.
    $this->artisan('audit:prune', ['--dry-run' => true])->expectsOutputToContain('(cap 1)')->assertSuccessful();
});

it('shows the limits, the last purge and whether the purge can take its lock', function (): void {
    $manager = retentionManager();

    $this->actingAs($manager)->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention', [
            'minimumAgeDays' => 365,
            'securityMinimumAgeDays' => 730,
            'securityLogNames' => ['auth', 'security', 'access', 'api-keys'],
            'lastPurge' => null,
            'purgeLock' => ['store' => 'database', 'isAvailable' => true],
        ]));
    // The check leaves no lock behind.
    expect(DB::table('cache_locks')->count())->toBe(0);

    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    agedActivity('expired', 400);
    Artisan::call('audit:prune');
    app(RecordActivityPurgeAction::class)->execute(true, ActivityPurgeResultData::fromCommandOutput(Artisan::output()));

    $this->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', true)
        ->where('activityRetention.lastPurge.deletedRows', 1)
        ->where('activityRetention.lastPurge.isOverLimit', false));

    config(['cache.default' => 'array']);
    app(RecordActivityPurgeAction::class)->execute(false, ActivityPurgeResultData::fromCommandOutput('The array cache store holds locks only within one process.'));

    $this->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', false)
        ->where('activityRetention.lastPurge.deletedRows', null)
        ->where('activityRetention.purgeLock', ['store' => 'array', 'isAvailable' => false]));
});

it('reports the lock as unavailable when the cache backend fails', function (): void {
    Schema::drop('cache_locks');

    expect(app(ActivityRetentionService::class)->purgeLock())->toBe(['store' => 'database', 'isAvailable' => false]);
});

it('schedules one daily purge, on one server, and records its result', function (): void {
    $purge = collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => str_contains((string) $event->command, 'audit:prune'));

    expect($purge->expression)->toBe('0 3 * * *')
        ->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()
        ->and($purge->withoutOverlapping)->toBeTrue();

    $purge->exitCode = 1;
    $purge->callAfterCallbacks(app());

    expect(Activity::query()->where('event', 'activity_purged')->sole()->properties['is_successful'])->toBeFalse();
});
