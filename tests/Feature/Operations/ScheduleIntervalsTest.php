<?php

declare(strict_types=1);

use App\Actions\StorePushedRuntimeAction;
use App\Enums\AlertEventEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Enums\ScheduledTaskStatusEnum;
use App\Jobs\RunSystemReportJob;
use App\Models\AlertLog;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\HealthStatusService;
use App\Services\QueueBurstService;
use App\Services\SelfMonitoringService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * The low-cost background schedule: nothing queries the database between two background
 * intervals, the scheduler can work the queue, and data that arrives once per push interval
 * raises no false alert and delays no real one by more than that interval.
 */
function scheduleWith(array $config): array
{
    config($config);
    app()->forgetInstance(Schedule::class);
    Illuminate\Support\Facades\Schedule::clearResolvedInstances();
    require base_path('routes/console.php');

    return collect(app(Schedule::class)->events())
        ->mapWithKeys(fn ($event): array => [trim((string) preg_replace("/^.*artisan'? /", '', (string) ($event->command ?? $event->description))) => $event->expression])
        ->all();
}

it('runs no task more often than the background interval', function (int $minutes, string $expression) {
    $schedule = scheduleWith(['excubia.background_interval_minutes' => $minutes]);
    $minutesOfTheHour = fn (string $cron): string => explode(' ', $cron)[0];

    expect($schedule['excubia:heartbeat'])->toBe($expression)
        ->and($schedule['excubia:evaluate-schedules'])->toBe($expression)
        ->and($schedule)->not->toHaveKey(QueueBurstService::COMMAND)
        ->and(array_values(array_unique(array_map($minutesOfTheHour, $schedule))))->toEqualCanonicalizing(['0', $minutesOfTheHour($expression)]);
})->with([[15, '*/15 * * * *'], [30, '*/30 * * * *']]);

it('rounds the background interval down to a divisor of an hour', function (string $value, int $minutes) {
    // $_SERVER is read before the values phpunit.xml sets.
    $_SERVER['EXCUBIA_BACKGROUND_INTERVAL_MINUTES'] = $value;

    try {
        expect((require base_path('config/excubia.php'))['background_interval_minutes'])->toBe($minutes);
    } finally {
        unset($_SERVER['EXCUBIA_BACKGROUND_INTERVAL_MINUTES']);
    }
})->with([['7', 6], ['25', 20], ['60', 30], ['15', 15], ['1', 1], ['-5', 1], ['0', 15], ['abc', 1]]);

it('keeps the package intervals and every minute when asked for', function () {
    $schedule = scheduleWith(['excubia.background_interval_minutes' => 1]);

    expect($schedule['excubia:heartbeat'])->toBe('* * * * *')
        ->and($schedule['mcp-oauth:complete-revocations'])->toBe('*/5 * * * *')
        ->and($schedule['excubia:evaluate-runtime-alerts'])->toBe('*/15 * * * *');
});

it('asks the cache for a pause only when a task is due', function (string $time, bool $isPausable) {
    scheduleWith(['excubia.background_interval_minutes' => 15]);
    Date::setTestNow($time);

    try {
        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        expect(Schedule::$pausable)->toBe($isPausable);
    } finally {
        Schedule::$pausable = Schedule::$interruptible = true;
    }
})->with([
    'between two intervals' => ['2026-12-23 10:07:00', false],
    'at an interval' => ['2026-12-23 10:15:00', true],
]);

it('works the queue last in the scheduler run without a permanent worker', function () {
    $schedule = scheduleWith(['excubia.background_interval_minutes' => 15, 'excubia.queue_runner' => 'scheduler']);

    expect(array_key_last($schedule))->toBe(QueueBurstService::COMMAND)
        ->and($schedule[QueueBurstService::COMMAND])->toBe('*/15 * * * *');
});

it('starts one detached queue run per request, after the response', function () {
    Process::fake();
    app(QueueBurstService::class)->startAfterResponse();
    app(QueueBurstService::class)->startAfterResponse();
    Process::assertNothingRan();

    app(DeferredCallbackCollection::class)->invoke();

    Process::assertRanTimes(fn ($process): bool => str_contains((string) $process->command, 'invoke-serialized-closure'), 1);
});

it('works an empty queue with the burst command and stops', function () {
    config(['queue.default' => 'database']);
    Queue::connection('database')->push(new RunSystemReportJob);

    // The whole suite shares this process, which passes the worker's default 128 MB.
    $this->artisan(QueueBurstService::COMMAND.' --memory=4096')->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(0);
});

it('answers the boot switch from local disk until the next interval starts, and after a change at once', function () {
    config(['cache.stores.file' => ['driver' => 'array'], 'excubia.background_interval_minutes' => 15]);
    Date::setTestNow('2026-12-23 10:07:00');
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['self_monitoring' => false]);
    $boot = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(SelfMonitoringService::class)->register(app());

        return count(DB::getQueryLog());
    };

    expect($boot())->toBe(1)
        ->and($boot())->toBe(0);

    Date::setTestNow('2026-12-23 10:14:59');
    expect($boot())->toBe(0);

    Date::setTestNow('2026-12-23 10:15:00');
    expect($boot())->toBe(1);

    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => false]);
    expect($boot())->toBe(1);
});

/** A project whose task runs hourly at minute 0, with run data since yesterday. */
function hourlyTaskProject(): array
{
    $project = Project::factory()->create();
    $taskId = hash('sha256', "artisan reports:send\0000 * * * *");
    $task = ScheduledTask::query()->forceCreate([
        'project_id' => $project->id, 'task_id' => $taskId, 'task' => 'artisan reports:send', 'expression' => '0 * * * *', 'timezone' => 'UTC',
        'environments' => [], 'late_after_minutes' => 5, 'position' => 0, 'created_at' => Date::now()->subDay(),
    ]);

    return [$project, $task];
}

function taskRunAggregate(ScheduledTask $task, string $bucket, string $outcome): array
{
    return [
        'type' => 'scheduledTask', 'bucket' => $bucket, 'sampleRate' => 1, 'count' => 1, 'errorCount' => $outcome === 'failed' ? 1 : 0,
        'totalMs' => 5.0, 'maxMs' => 5.0, 'task' => $task->task, 'taskId' => $task->task_id, 'outcome' => $outcome,
    ];
}

it('alerts a failed task when its batch arrives and never misses one whose batch is still due', function () {
    Queue::fake();
    config(['excubia.push_interval_minutes' => 15]);
    Date::setTestNow('2026-12-23 09:15:05');
    [$project, $task] = hourlyTaskProject();
    app(StorePushedRuntimeAction::class)->execute($project, (string) Str::uuid(), [taskRunAggregate($task, '2026-12-23T09:00:00Z', 'finished')]);
    expect($task->refresh()->status)->toBe(ScheduledTaskStatusEnum::OnTime);

    // 10:00 ran, but its batch comes with the 10:15 push: no verdict yet.
    Date::setTestNow('2026-12-23 10:15:00');
    $this->artisan('excubia:evaluate-schedules')->assertSuccessful();
    expect($task->refresh()->status)->toBe(ScheduledTaskStatusEnum::OnTime);

    Date::setTestNow('2026-12-23 10:15:05');
    app(StorePushedRuntimeAction::class)->execute($project, (string) Str::uuid(), [taskRunAggregate($task, '2026-12-23T10:00:00Z', 'failed')]);

    expect($task->refresh()->status)->toBe(ScheduledTaskStatusEnum::Failed)
        ->and(AlertLog::query()->where('event', AlertEventEnum::ScheduleFailed->value)->count())->toBe(1);
});

it('judges a silent server and a failing check by the push interval', function () {
    config(['excubia.push_interval_minutes' => 15]);
    expect(HealthStatusService::staleMinutes())->toBe(19)
        ->and(HealthStatusService::failingReadings())->toBe(1);

    config(['excubia.push_interval_minutes' => 1]);
    expect(HealthStatusService::staleMinutes())->toBe(5)
        ->and(HealthStatusService::failingReadings())->toBe(2);
});

it('tells open pages the background interval in server time, so their live health reload shares its wake-up', function () {
    $this->seed(PermissionSeeder::class);
    config(['excubia.background_interval_minutes' => 10]);
    Date::setTestNow('2027-01-02 09:07:00');

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('backgroundInterval', [
            'minutes' => 10,
            'reloadOffsetSeconds' => 40,
            'reloadWindowSeconds' => 40,
            'serverTime' => Date::now()->getTimestampMs(),
        ]));
});

it('renews the server time with the partial reload of live health', function () {
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2027-01-02 09:15:40');

    $response = $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value))
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'dashboard',
            'X-Inertia-Partial-Data' => 'liveHealth,backgroundInterval',
            'X-Requested-With' => 'XMLHttpRequest',
        ])
        ->get(route('dashboard'))
        ->assertOk();

    expect(array_keys($response->json('props')))->toContain('liveHealth', 'backgroundInterval')
        ->and($response->json('props.backgroundInterval.serverTime'))->toBe(Date::now()->getTimestampMs());
});
