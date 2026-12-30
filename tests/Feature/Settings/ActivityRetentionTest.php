<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(WithConsoleEvents::class);

/**
 * Activity log retention (Settings → General): the saved policy, its limits, and the purge of
 * qiick/laravel-audit that applies it. Access to the form is covered with every other settings
 * page in ProjectSettingsTest.
 */
beforeEach(function (): void {
    // The package defaults, also when a developer's own .env keeps the visitor details.
    config(['audit.retention' => []]);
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
    $lastSeededId = Activity::query()->max('id');

    foreach (['default', 'auth'] as $logName) {
        agedActivity("{$logName} newest", 1, $logName);
        agedActivity("{$logName} 450 days", 450, $logName);
        agedActivity("{$logName} 600 days", 600, $logName);
        agedActivity("{$logName} 800 days", 800, $logName);
    }
    agedActivity('only entry of its log', 900, 'ai');
    // Rows from before log names, and a log without any other row.
    agedActivity('unnamed newest', 1, 'unnamed');
    agedActivity('unnamed 450 days', 450, 'unnamed');
    agedActivity('unnamed 600 days', 600, 'unnamed');
    DB::table('activity_log')->where('log_name', 'unnamed')->update(['log_name' => null]);
    agedActivity('held', 900);
    DB::table('activity_log')->where('description', 'held')->update(['retain_until' => now()->addYear()]);

    $this->artisan('audit:prune')->expectsOutputToContain('Purged 3 general rows and 1 security rows.')->assertSuccessful();

    expect(Activity::query()->where('id', '>', $lastSeededId)->orderBy('id')->pluck('description')->all())->toBe([
        'default newest', 'default 450 days', 'auth newest', 'auth 450 days', 'auth 600 days', 'only entry of its log', 'unnamed newest', 'unnamed 450 days', 'held',
    ]);
});

it('passes the maximum entries to the purge', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => 1]);
    agedActivity('first', 1);
    agedActivity('second', 1);

    // A dry run: a capped live purge refuses to run inside the transaction of this test.
    $this->artisan('audit:prune', ['--dry-run' => true])->expectsOutputToContain('(cap 1)')->assertSuccessful();
});

it('shows the limits, the last purge and whether the purge can run', function (): void {
    $manager = retentionManager();

    $this->actingAs($manager)->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention', [
            'minimumAgeDays' => 365,
            'securityMinimumAgeDays' => 730,
            'securityLogNames' => ['auth', 'security', 'access', 'api-keys'],
            'lastPurge' => null,
            'readiness' => ['isReady' => true, 'problems' => []],
        ]));

    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    agedActivity('expired', 400);
    app(PurgeActivityLogAction::class)->execute();

    $this->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', true)
        ->where('activityRetention.lastPurge.deletedRows', 1)
        ->where('activityRetention.lastPurge.hasRemainingWork', false)
        ->where('activityRetention.lastPurge.isOverLimit', false));

    config(['cache.default' => 'array']);
    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class);

    $this->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', false)
        ->where('activityRetention.lastPurge.deletedRows', null)
        ->where('activityRetention.readiness.isReady', false)
        ->where('activityRetention.readiness.problems.0', fn (string $problem): bool => str_contains($problem, 'CACHE_STORE')));
});

it('checks the readiness at most once a minute, and still answers when the cache backend fails', function (): void {
    // A missing SQLite file fails on connection, so the transaction of this test stays usable.
    config(['database.connections.broken' => ['driver' => 'sqlite', 'database' => '/missing/cache.sqlite']]);
    $breakCache = function (string $setting): void {
        config(["cache.stores.database.{$setting}" => 'broken']);
        Cache::forgetDriver('database');
    };
    $retention = app(ActivityRetentionService::class);
    expect($retention->readiness()['isReady'])->toBeTrue();

    $breakCache('lock_connection');
    expect($retention->readiness()['isReady'])->toBeTrue();

    $this->travel(61)->seconds();
    expect($retention->readiness()['isReady'])->toBeFalse();

    $breakCache('connection');
    expect($retention->readiness()['isReady'])->toBeFalse();
});

it('limits each run and lets the next one continue', function (): void {
    config(['audit.prune.max_rows_per_run' => 2]);
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    foreach (['a', 'b', 'c'] as $description) {
        agedActivity($description, 400);
    }

    $retention = app(ActivityRetentionService::class);
    app(PurgeActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['deletedRows' => 2, 'hasRemainingWork' => true]);

    app(PurgeActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['deletedRows' => 1, 'hasRemainingWork' => false]);
});

it('purges healthy partitions, records a partial purge and fails when a damaged audit chain was skipped', function (): void {
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    agedActivity('expired', 400);
    DB::table('audit_chain_evidence')->insert([
        'activity_table' => 'activity_log', 'chain_partition' => 'damaged-organisation', 'first_position' => 7, 'last_position' => 7,
        'content_hash' => 'hash', 'created_at' => now(), 'kind' => 'historical-break', 'digest' => 'digest',
    ]);

    expect(fn () => app(PurgeActivityLogAction::class)->execute())
        ->toThrow(RuntimeException::class, 'skipped damaged audit chains: damaged-organisation');

    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'deletedRows' => 1]);
});

it('completes one batch when the search used up the time limit, and lets the next run continue', function (): void {
    config(['audit.prune.max_seconds_per_run' => 1, 'audit.prune.chunk_size' => 1]);
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    agedActivity('first', 401);
    agedActivity('second', 400);
    $isSlow = true;
    DB::listen(function (QueryExecuted $query) use (&$isSlow): void {
        if ($isSlow && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'activity_log')) {
            $isSlow = false;
            usleep(1_100_000);
        }
    });

    $retention = app(ActivityRetentionService::class);
    app(PurgeActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => 1, 'hasRemainingWork' => true])
        ->and(DB::table('cache_locks')->where('key', 'like', '%retention-purge%')->exists())->toBeFalse();

    app(PurgeActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => 1, 'hasRemainingWork' => false]);
});

it('removes the visitor details from kept entries past the longer of the maximum age and 730 days', function (int $maximumAgeDays, int $keptAgeDays, int $clearedAgeDays): void {
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => $maximumAgeDays]);
    $details = ['ip' => '192.0.2.1', 'user_agent' => 'Browser', 'identifier' => 'typed-name'];
    foreach (['default', 'auth'] as $logName) {
        agedActivity("{$logName} kept", $keptAgeDays, $logName);
        agedActivity("{$logName} cleared", $clearedAgeDays, $logName);
        agedActivity("{$logName} held", $clearedAgeDays, $logName);
        DB::table('activity_log')->where('description', "{$logName} held")->update(['retain_until' => now()->addYear()]);
    }
    DB::table('activity_log')->whereIn('log_name', ['default', 'auth'])->update(['properties' => json_encode([...$details, 'reason' => 'expired'])]);

    app(PurgeActivityLogAction::class)->execute();

    $properties = fn (string $description): ?array => Activity::query()->where('description', $description)->sole()->properties?->all();
    foreach (['default', 'auth'] as $logName) {
        // toEqual: MySQL does not keep the key order of a JSON object.
        expect($properties("{$logName} kept"))->toEqual([...$details, 'reason' => 'expired'])
            ->and($properties("{$logName} held"))->toEqual([...$details, 'reason' => 'expired'])
            ->and($properties("{$logName} cleared"))->toBe(['reason' => 'expired']);
    }
    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['deletedRows' => 0, 'clearedRows' => 2]);
})->with([
    'the 730 days' => [365, 700, 760],
    'a longer maximum age' => [1000, 900, 1100],
]);

it('keeps the visitor details of old entries only when AUDIT_KEEP_VISITOR_DETAILS is true', function (?string $value, array $remaining): void {
    $environment = Env::getRepository();
    // A developer's own .env may set the variable.
    $value === null ? $environment->clear('AUDIT_KEEP_VISITOR_DETAILS') : $environment->set('AUDIT_KEEP_VISITOR_DETAILS', $value);

    try {
        config(['audit.retention' => (require config_path('audit.php'))['retention']]);
    } finally {
        $environment->clear('AUDIT_KEEP_VISITOR_DETAILS');
    }
    agedActivity('old entry', 760, 'auth');
    DB::table('activity_log')->where('description', 'old entry')->update(['properties' => json_encode([
        'ip' => '192.0.2.1', 'user_agent' => 'Browser', 'identifier' => 'typed-name', 'reason' => 'kept',
    ])]);

    app(PurgeActivityLogAction::class)->execute();

    $properties = DB::table('activity_log')->where('description', 'old entry')->value('properties');
    expect(array_keys(json_decode((string) $properties, true)))->toEqualCanonicalizing($remaining);
})->with([
    'unset' => [null, ['reason']],
    'false' => ['false', ['reason']],
    'true' => ['true', ['ip', 'user_agent', 'identifier', 'reason']],
]);

it('keeps the error of the purge when neither recording nor reporting works', function (): void {
    config(['cache.default' => 'array']);
    $failedSteps = [];
    DB::connection()->beforeExecuting(function (string $query) use (&$failedSteps): void {
        if (preg_match('/^insert into .activity_log./', $query) === 1) {
            $failedSteps[] = 'record';

            throw new RuntimeException('Recording failed.');
        }
    });
    app(ExceptionHandler::class)->reportable(function (Throwable $failure) use (&$failedSteps): void {
        $failedSteps[] = 'report';

        throw new RuntimeException('Reporting failed.');
    });

    expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class, 'CACHE_STORE')
        ->and($failedSteps)->toBe(['record', 'report']);
});

it('schedules one daily purge on one server', function (): void {
    $purge = collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => str_contains($event->command.$event->description, 'audit:prune'));

    expect($purge->expression)->toBe('0 3 * * *')
        ->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()
        ->and($purge->withoutOverlapping)->toBeTrue()
        ->and($purge->expiresAt)->toBe(10);

    $purge->run(app());

    expect(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => true, 'deletedRows' => 0]);
});
