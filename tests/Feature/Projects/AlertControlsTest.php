<?php

declare(strict_types=1);

use App\Actions\IssueAlertWebhookSecretAction;
use App\Actions\ReconcileAlertWebhookHistoryAction;
use App\Actions\SaveAlertWebhookAction;
use App\Actions\StorePushedReportAction;
use App\Enums\AlertEventEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Enums\SeverityEnum;
use App\Jobs\DeliverAlertJob;
use App\Jobs\SendAlertWebhooksJob;
use App\Mail\WeeklyDigestMail;
use App\Models\Activity;
use App\Models\AlertLog;
use App\Models\AlertMute;
use App\Models\ExceptionGroup;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Models\Role;
use App\Models\RuntimeAggregate;
use App\Models\User;
use App\Services\AlertDispatcherService;
use App\Services\AlertSuppressionService;
use App\Services\AlertWebhookService;
use App\Services\ProjectAlertsService;
use App\Services\RuntimeAlertsService;
use App\Services\SettingsRepositoryService;
use App\Services\WeeklyDigestService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;

/**
 * Alert controls (#114): mutes of a rule or an issue, maintenance windows and maintenance mode,
 * all applied where every alert passes (AlertDispatcherService); the alert history with its
 * delivery outcomes; the Alerts tab; the optional runtime rules (#107); the weekly digest.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    Http::preventStrayRequests();
    Queue::fake();
    Date::setTestNow('2026-11-10 12:00:00');
    configureAlertWebhook('https://93.184.216.34/excubia');
    app(SettingsRepositoryService::class)->save([
        // An IP literal: the address check needs no DNS lookup in tests.
    ]);
});

function controlsAdmin(RoleEnum $role = RoleEnum::SuperAdmin): User
{
    return assignTestRole(User::factory()->create(), $role->value);
}

/**
 * Stores a report whose findings all fail, as excubia-core sends it.
 *
 * @param  list<array{0: string, 1: string, 2?: string}>  $findings  [subject, severity, checkId]
 */
function controlsReport(Project $project, array $findings): void
{
    app(StorePushedReportAction::class)->execute($project, (string) Str::uuid(), Date::now(), [
        'schemaVersion' => 1,
        'checks' => [[
            'checkId' => 'composer-audit',
            'name' => 'Composer audit',
            'status' => $findings === [] ? 'pass' : 'fail',
            'findings' => array_map(fn (array $finding): array => [
                'checkId' => $finding[2] ?? 'composer-audit', 'severity' => $finding[1], 'status' => 'fail', 'subject' => $finding[0],
                'message' => $finding[0] === 'maintenance-mode' ? 'The application is in maintenance mode.' : 'Known vulnerability', 'fixHint' => '', 'evidenceUrl' => null,
            ], $findings),
        ]],
        'upgradePlan' => [],
    ]);
}

/**
 * @return list<string> "event:status:reason" of the project's alert history, oldest first
 */
function alertHistory(Project $project): array
{
    return AlertLog::query()->where('project_id', $project->id)->orderBy('id')->get()
        ->map(fn (AlertLog $log): string => "{$log->event}:{$log->status}:".($log->reason ?? '-'))
        ->all();
}

it('logs every alert and suppresses a muted rule until the mute ends', function () {
    $project = Project::factory()->create();
    $alerts = app(AlertDispatcherService::class);

    $alerts->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    AlertMute::query()->create(['project_id' => $project->id, 'event' => 'project.stale', 'until' => Date::now()->addHour()]);
    $alerts->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    Date::setTestNow(Date::now()->addHours(2));
    $alerts->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');

    expect(alertHistory($project))->toBe(['project.stale:queued:-', 'project.stale:suppressed:muted', 'project.stale:queued:-']);
    expect(alertWebhookEvents())->toBe(['project.stale', 'project.stale']);
});

it('mutes one issue without muting the rest of the rule', function () {
    $project = Project::factory()->create();
    controlsReport($project, []);
    controlsReport($project, [['first/package', 'high']]);
    $first = AlertLog::query()->where('event', 'finding.new')->sole();

    $this->actingAs(controlsAdmin())
        ->post(route('projects.alert-mutes.store', $project), ['alert_id' => $first->id, 'scope' => 'issue', 'duration' => 'forever'])
        ->assertRedirect();

    controlsReport($project, []);
    controlsReport($project, [['first/package', 'high'], ['second/package', 'high']]);

    expect(AlertMute::query()->sole())->subject->toBe('composer-audit|first/package|')->until->toBeNull()
        ->and(AlertLog::query()->where('event', 'finding.new')->orderBy('id')->get()->map(fn (AlertLog $log): string => "{$log->summary}:{$log->status}")->all())
        ->toBe(['first/package: Known vulnerability:queued', 'first/package: Known vulnerability:suppressed', 'second/package: Known vulnerability:queued']);
});

it('snoozes a rule for 1 h, 24 h or 7 d and unmutes it', function (string $duration, int $hours) {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    $admin = controlsAdmin();

    $this->actingAs($admin)
        ->post(route('projects.alert-mutes.store', $project), ['alert_id' => AlertLog::query()->value('id'), 'scope' => 'rule', 'duration' => $duration])
        ->assertInertiaFlash('toast.type', 'success');

    $mute = AlertMute::query()->sole();
    expect($mute->subject)->toBeNull()
        ->and($mute->until?->equalTo(Date::now()->addHours($hours)))->toBeTrue()
        ->and($mute->user_id)->toBe($admin->id);

    $this->actingAs($admin)->delete(route('projects.alert-mutes.destroy', [$project, $mute]))->assertRedirect();
    expect(AlertMute::query()->count())->toBe(0);
})->with([['1h', 1], ['24h', 24], ['7d', 168]]);

it('refuses alert controls to users who cannot edit the project, and foreign rows', function () {
    $project = Project::factory()->create();
    $other = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $other, 'no report');
    $foreignMute = AlertMute::query()->create(['project_id' => $other->id, 'event' => 'project.stale']);
    $reader = controlsAdmin(RoleEnum::Reader);
    $admin = controlsAdmin();

    $this->actingAs($reader)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'x', 'recurrence' => 'weekly', 'timezone' => 'UTC', 'weekdays' => [1], 'start_time' => '02:00', 'duration_minutes' => 30])
        ->assertForbidden();
    $this->actingAs($reader)->delete(route('projects.alert-mutes.destroy', [$other, $foreignMute]))->assertForbidden();

    $this->actingAs($admin)->delete(route('projects.alert-mutes.destroy', [$project, $foreignMute]))->assertNotFound();
    // The alert belongs to another project, and a rule-level alert has no issue to mute.
    $this->actingAs($admin)
        ->post(route('projects.alert-mutes.store', $project), ['alert_id' => AlertLog::query()->value('id'), 'scope' => 'rule', 'duration' => '1h'])
        ->assertSessionHasErrors('alert_id');
    $this->actingAs($admin)
        ->post(route('projects.alert-mutes.store', $other), ['alert_id' => AlertLog::query()->value('id'), 'scope' => 'issue', 'duration' => '1h'])
        ->assertStatus(422);
});

it('stores maintenance windows in UTC and suppresses alerts while one is in force', function () {
    $project = Project::factory()->create();
    $admin = controlsAdmin();

    $this->actingAs($admin)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Upgrade', 'recurrence' => 'once', 'timezone' => 'Europe/Rome', 'starts_at' => '2026-11-10 13:00', 'ends_at' => '2026-11-10 12:00'])
        ->assertSessionHasErrors(['starts_at', 'ends_at']);

    // #437: 12:45 in Rome is 11:45 UTC, already over at 12:00 UTC (a UTC `after:now` would accept it).
    $this->actingAs($admin)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Late', 'recurrence' => 'once', 'timezone' => 'Europe/Rome', 'starts_at' => '2026-11-10T12:00', 'ends_at' => '2026-11-10T12:45'])
        ->assertSessionHasErrors(['ends_at' => 'The end must be in the future: this window would silence nothing.']);

    // Rome skips 02:00–03:00 on 2027-03-28: such a time would be stored shifted.
    $this->actingAs($admin)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Gap', 'recurrence' => 'once', 'timezone' => 'Europe/Rome', 'starts_at' => '2027-03-28T02:30', 'ends_at' => '2027-03-28T04:00'])
        ->assertSessionHasErrors(['starts_at' => 'This time does not exist in the chosen timezone (the clocks skip it).']);

    $this->actingAs($admin)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Backwards', 'recurrence' => 'once', 'timezone' => 'UTC', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T10:00'])
        ->assertSessionHasErrors(['ends_at' => 'The end must be after the start.']);

    // 12:30–14:00 in Rome is 11:30–13:00 UTC: in force at 12:00 UTC. The drawer also sends the
    // (empty) weekly fields; a one-off window ignores them (#421).
    $this->actingAs($admin)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Upgrade', 'recurrence' => 'once', 'timezone' => 'Europe/Rome', 'starts_at' => '2026-11-10T12:30', 'ends_at' => '2026-11-10T14:00', 'weekdays' => [], 'start_time' => '02:00', 'duration_minutes' => '60'])
        ->assertSessionHasNoErrors();

    $window = MaintenanceWindow::query()->sole();
    expect($window->starts_at?->toIso8601ZuluString())->toBe('2026-11-10T11:30:00Z');

    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    // A token change is a security event: maintenance does not hide it.
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectTokenChanged, $project, 'push token rotated');

    expect(alertHistory($project))->toBe(['project.stale:suppressed:maintenance_window', 'project.token_changed:queued:-']);

    $this->actingAs($admin)->delete(route('projects.maintenance-windows.destroy', [$project, $window]))->assertRedirect();
    expect(MaintenanceWindow::query()->count())->toBe(0);
});

it('validates weekly maintenance windows', function () {
    $project = Project::factory()->create();
    $administrator = controlsAdmin();

    $this->actingAs($administrator)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Nightly', 'recurrence' => 'weekly', 'timezone' => 'Mars/Olympus', 'weekdays' => [8], 'start_time' => '25:00', 'duration_minutes' => 20000])
        ->assertSessionHasErrors(['timezone', 'weekdays.0', 'start_time', 'duration_minutes']);

    $this->actingAs($administrator)
        ->post(route('projects.maintenance-windows.store', $project), ['name' => 'Nightly', 'recurrence' => 'weekly', 'timezone' => 'Asia/Tokyo', 'weekdays' => [1, 2], 'start_time' => '23:00', 'duration_minutes' => 120])
        ->assertSessionHasNoErrors();

    expect(MaintenanceWindow::query()->sole())
        ->weekdays->toBe([1, 2])->start_time->toBe('23:00')->starts_at->toBeNull();
});

it('honours the core maintenance mode finding, except for schedule and token events', function () {
    $project = Project::factory()->create();
    controlsReport($project, []);
    controlsReport($project, [['maintenance-mode', 'medium', 'laravel-maintenance-mode'], ['some/package', 'high']]);
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ScheduleFailed, $project, 'artisan reports:send: failed', subject: 'task');

    expect(alertHistory($project))->toBe([
        'finding.new:suppressed:maintenance_mode',
        'finding.new:suppressed:maintenance_mode',
        'project.worsened:suppressed:maintenance_mode',
        'schedule.failed:queued:-',
    ]);
});

it('records each channel delivery on the alert history', function () {
    // Two alerts of the same event in a row: the hourly throttle (#22) would hold the second.
    config(['excubia.alert_throttle_minutes' => 0]);
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    // The first delivery is accepted; the second answers 410 Gone, which ends it at once.
    $responses = [204, 410];
    bindPinnedAlertClient(app(HostResolverContract::class), static function () use (&$responses) {
        return Http::response('', array_shift($responses) ?? 500);
    });
    app()->call([new SendAlertWebhooksJob, 'handle']);

    expect(AlertLog::query()->orderBy('id')->get()->map(fn (AlertLog $log): array => [$log->status, $log->deliveries])->all())
        ->toBe([['sent', ['webhook' => 'sent']], ['failed', ['webhook' => 'failed']]]);
});

it('skips an alert no channel takes', function () {
    app(SaveAlertWebhookAction::class)->execute(null, User::factory()->create());
    $project = Project::factory()->create();

    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');

    expect(alertHistory($project))->toBe(['project.stale:skipped:-']);
});

it('suppresses through a one-off window in force among ended ones and a weekly window', function () {
    $project = Project::factory()->create();
    $ended = array_map(fn (int $day): array => ['project_id' => $project->id, 'public_id' => (string) Str::uuid7(), 'name' => "Ended {$day}", 'recurrence' => 'once', 'timezone' => 'UTC',
        'starts_at' => Date::now()->subDays($day + 1), 'ends_at' => Date::now()->subDays($day), 'created_at' => Date::now(), 'updated_at' => Date::now()], range(1, 250));
    MaintenanceWindow::query()->insert($ended);
    $suppression = app(AlertSuppressionService::class);

    expect($suppression->isInMaintenanceWindow($project))->toBeFalse();

    MaintenanceWindow::query()->create(['project_id' => $project->id, 'name' => 'Now', 'recurrence' => 'once', 'timezone' => 'UTC', 'starts_at' => Date::now()->subMinute(), 'ends_at' => Date::now()->addHour()]);
    expect($suppression->isInMaintenanceWindow($project))->toBeTrue()
        ->and($suppression->isInMaintenanceWindow($project, Date::now()->addHours(2)))->toBeFalse();

    // A weekly window keeps its PHP check: every weekday from the window's start on.
    MaintenanceWindow::query()->create(['project_id' => $project->id, 'name' => 'Weekly', 'recurrence' => 'weekly', 'weekdays' => range(1, 7), 'start_time' => '00:00', 'duration_minutes' => 1439, 'timezone' => 'UTC']);
    expect($suppression->isInMaintenanceWindow($project, Date::now()->addHours(2)))->toBeTrue();
});

it('pages the mutes and windows of the Alerts tab by cursor, so the 101st is reachable', function () {
    $project = Project::factory()->create();
    $now = Date::now();
    $size = ProjectAlertsService::LIST_PAGE_SIZE;
    AlertMute::query()->insert(array_map(fn (int $index): array => ['project_id' => $project->id, 'public_id' => (string) Str::uuid7(), 'event' => 'project.stale', 'subject' => "subject-{$index}", 'label' => sprintf('Issue %03d', $index), 'created_at' => $now, 'updated_at' => $now], range(1, $size + 1)));
    MaintenanceWindow::query()->insert(array_map(fn (int $index): array => ['project_id' => $project->id, 'public_id' => (string) Str::uuid7(), 'name' => sprintf('Window %03d', $index), 'recurrence' => 'once', 'timezone' => 'UTC', 'starts_at' => $now, 'ends_at' => $now->copy()->addHour(), 'created_at' => $now, 'updated_at' => $now], range(1, $size + 1)));
    $admin = controlsAdmin();
    $cursors = [];

    $this->actingAs($admin)->get(route('projects.view', [$project->slug, 'alerts']))
        ->assertInertia(function (Assert $page) use ($size, &$cursors) {
            $page->has('alerts.mutes', $size)
                ->where('alerts.mutes.0.label', sprintf('Issue %03d', $size + 1))
                ->where('alerts.mutesTotal', $size + 1)
                ->has('alerts.windows', $size)
                ->where('alerts.windows.0.name', 'Window 001')
                ->where('alerts.windowsTotal', $size + 1);
            $cursors = ['mutes' => $page->toArray()['props']['alerts']['mutesNext'], 'windows' => $page->toArray()['props']['alerts']['windowsNext']];
        });

    // The next page holds the last one of each list and ends the list.
    $this->getJson(route('projects.alert-lists.show', [$project, 'mutes', 'cursor' => $cursors['mutes']]))
        ->assertOk()->assertJsonPath('data.0.label', 'Issue 001')->assertJsonPath('next', null)->assertJsonPath('total', $size + 1);
    $this->getJson(route('projects.alert-lists.show', [$project, 'windows', 'cursor' => $cursors['windows']]))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', sprintf('Window %03d', $size + 1))->assertJsonPath('next', null);
    // A forged cursor starts over instead of reaching the query.
    $this->getJson(route('projects.alert-lists.show', [$project, 'mutes', 'cursor' => base64_encode('{"id":1,"_pointsToNextItems":true}')]))
        ->assertOk()->assertJsonCount($size, 'data');
    $this->actingAs(User::factory()->create())->getJson(route('projects.alert-lists.show', [$project, 'mutes']))->assertForbidden();
});

it('lists the first projects of a digest and says when more changed', function () {
    foreach (range(1, WeeklyDigestService::PROJECT_LIMIT + 2) as $index) {
        $project = Project::factory()->create(['name' => sprintf('Project %02d', $index)]);
        $project->scheduledTasks()->create(['task_id' => str_repeat('b', 64), 'task' => 'artisan reports:send', 'expression' => '0 3 * * *', 'timezone' => 'UTC', 'environments' => []])
            ->forceFill(['status' => 'missed'])->save();
    }

    $projects = app(WeeklyDigestService::class)->forUser(controlsAdmin());
    $html = (new WeeklyDigestMail($projects ?? []))->render();

    // One project past the limit tells the mail to say so; the rest is never built.
    expect($projects)->toHaveCount(WeeklyDigestService::PROJECT_LIMIT + 1)
        ->and($html)->toContain('Project 25')->not->toContain('Project 26')
        ->and($html)->toContain('More projects changed than this email lists.');
});

it('shows the history, mutes and windows on the Alerts tab', function () {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ScheduleFailed, $project, 'artisan reports:send: failed', subject: 'task-1');
    AlertMute::query()->create(['project_id' => $project->id, 'event' => 'schedule.failed', 'subject' => 'task-1', 'label' => 'artisan reports:send']);
    AlertMute::query()->create(['project_id' => $project->id, 'event' => 'project.stale', 'until' => Date::now()->subMinute()]);
    MaintenanceWindow::query()->create(['project_id' => $project->id, 'name' => 'Nightly', 'recurrence' => 'weekly', 'weekdays' => [2], 'start_time' => '12:00', 'duration_minutes' => 60, 'timezone' => 'UTC']);

    $this->actingAs(controlsAdmin())->get(route('projects.view', [$project->slug, 'alerts']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('projects/show')
            ->where('view', 'alerts')
            ->where('canManageAlerts', true)
            ->where('alerts.history.0.event', 'schedule.failed')
            ->where('alerts.history.0.status', 'queued')
            ->where('alerts.history.0.has_subject', true)
            ->where('alerts.history.0.deliveries.webhook', 'queued')
            ->has('alerts.mutes', 1)
            ->where('alerts.mutes.0.is_issue', true)
            ->where('alerts.windows.0.is_active', true)
            ->where('alerts.isInMaintenanceMode', false)
            ->missing('alerts.history.0.subject'));

    // The data stays off the other tabs, and readers cannot manage alerts.
    $this->actingAs(controlsAdmin(RoleEnum::Reader))->get(route('projects.show', $project->slug))
        ->assertInertia(fn (Assert $page) => $page->where('alerts', null)->where('canManageAlerts', false));
});

it('saves the runtime alert rules in Settings → Integrations', function () {
    $administrator = controlsAdmin();
    $filter = ['minimum_severity' => 'high', 'event_types' => ['finding.new']];
    $channels = ['channels' => ['webhook' => $filter, 'slack' => $filter, 'telegram' => $filter]];

    $this->actingAs($administrator)->put(route('project.integrations.update'), [
        ...$channels,
        'alert_cache_hit_ratio_below' => '80',
        'alert_delivery_failures_enabled' => '1',
        'alert_log_spike_per_hour' => '',
    ])->assertSessionHasNoErrors();

    $settings = app(SettingsRepositoryService::class);
    expect($settings->alertCacheHitRatioBelow())->toBe(80)
        ->and($settings->shouldAlertDeliveryFailures())->toBeTrue()
        ->and($settings->alertLogSpikePerHour())->toBeNull();

    $this->actingAs($administrator)->get(route('project.integrations.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.alert_cache_hit_ratio_below', 80)
            ->where('events', fn ($events): bool => collect($events)->contains('runtime.log_spike')));

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_cache_hit_ratio_below' => '150'])
        ->assertSessionHasErrors('alert_cache_hit_ratio_below');
});

/**
 * @param  array<string, string>  $dimensions
 * @param  array<string, int>  $metrics
 */
function alertRuntimeRow(Project $project, string $type, array $dimensions, int $count, int $errors = 0, array $metrics = []): void
{
    RuntimeAggregate::query()->create([
        'project_id' => $project->id,
        'type' => $type,
        'bucket' => Date::now()->subMinutes(10)->startOfMinute(),
        'sample_rate' => 1,
        'dimension_key' => hash('sha256', $type.json_encode($dimensions)),
        'dimensions' => $dimensions,
        'count' => $count,
        'error_count' => $errors,
        'metrics' => $metrics === [] ? null : $metrics,
    ]);
}

it('raises the runtime alert rules once per hour and subject, only when they are on', function () {
    $project = Project::factory()->create();
    alertRuntimeRow($project, 'cache', ['store' => 'redis', 'keyPrefix' => 'app'], 0, metrics: ['hits' => 50, 'misses' => 150]);
    alertRuntimeRow($project, 'cache', ['store' => 'array', 'keyPrefix' => 'app'], 0, metrics: ['hits' => 5, 'misses' => 5]);
    alertRuntimeRow($project, 'mail', ['mailable' => 'App\\Mail\\Invoice', 'mailer' => 'smtp'], 3, 2);
    alertRuntimeRow($project, 'notification', ['notification' => 'App\\Notifications\\Welcome', 'channel' => 'mail'], 4, 0);
    alertRuntimeRow($project, 'logLevel', ['level' => 'error', 'channel' => 'payments'], 60);
    alertRuntimeRow($project, 'logLevel', ['level' => 'warning', 'channel' => 'payments'], 500);
    alertRuntimeRow($project, 'logLevel', ['level' => 'error', 'channel' => 'stack'], 3);

    $this->artisan('excubia:evaluate-runtime-alerts')->expectsOutputToContain('No runtime alert rule is on')->assertSuccessful();
    expect(AlertLog::query()->count())->toBe(0);

    app(SettingsRepositoryService::class)->save(['alert_cache_hit_ratio_below' => 80, 'alert_delivery_failures_enabled' => true, 'alert_log_spike_per_hour' => 50]);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    expect(AlertLog::query()->orderBy('id')->get()->map(fn (AlertLog $log): string => "{$log->event}|{$log->subject}")->all())->toBe([
        'runtime.cache_hit_ratio_low|cache:redis',
        'runtime.delivery_failed|mail:App\\Mail\\Invoice',
        'runtime.log_spike|log:payments',
    ]);

    Date::setTestNow(Date::now()->addMinutes(61));
    alertRuntimeRow($project, 'logLevel', ['level' => 'critical', 'channel' => 'payments'], 70);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    expect(AlertLog::query()->where('event', 'runtime.log_spike')->count())->toBe(2);
});

it('alerts series number 1001 that crosses its threshold, whatever the series before it', function () {
    $project = Project::factory()->create();
    $bucket = Date::now()->subMinutes(10)->startOfMinute();
    $rows = array_map(function (int $index) use ($project, $bucket): array {
        $dimensions = ['mailable' => sprintf('App\\Mail\\M%04d', $index), 'mailer' => 'smtp'];

        // The first thousand fail more often: a cap by failures would drop the last one.
        return ['project_id' => $project->id, 'type' => 'mail', 'bucket' => $bucket, 'sample_rate' => 1, 'dimension_key' => hash('sha256', (string) json_encode($dimensions)),
            'dimensions' => json_encode($dimensions), 'count' => 5, 'error_count' => $index === 1001 ? 1 : 5];
    }, range(1, 1001));

    foreach (array_chunk($rows, 200) as $chunk) {
        RuntimeAggregate::query()->insert($chunk);
    }

    app(SettingsRepositoryService::class)->save(['alert_delivery_failures_enabled' => true]);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    // 1001 series span three keyset pages of 500; every failing one alerts.
    expect(RuntimeAlertsService::SERIES_PAGE_SIZE)->toBeLessThan(1001)
        ->and(AlertLog::query()->where('event', 'runtime.delivery_failed')->count())->toBe(1001)
        ->and(AlertLog::query()->where('subject', 'mail:App\\Mail\\M1001')->exists())->toBeTrue();
});

it('cools down a runtime alert whose subject is longer than the column (#193)', function () {
    $project = Project::factory()->create();
    $channel = str_repeat('c', 400);
    alertRuntimeRow($project, 'logLevel', ['level' => 'error', 'channel' => $channel], 60);
    app(SettingsRepositoryService::class)->save(['alert_log_spike_per_hour' => 50]);

    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    expect(AlertLog::query()->pluck('subject')->all())->toBe([mb_substr("log:{$channel}", 0, AlertLog::SUBJECT_LENGTH)]);
});

it('saves the billing webhook rules in Settings → Integrations, off by default (#178)', function () {
    $administrator = controlsAdmin();
    $filter = ['minimum_severity' => 'high', 'event_types' => ['finding.new']];
    $channels = ['channels' => ['webhook' => $filter, 'slack' => $filter, 'telegram' => $filter]];
    $settings = app(SettingsRepositoryService::class);

    expect($settings->alertBillingWebhookFailuresPerHour())->toBeNull()
        ->and($settings->shouldAlertBillingPaymentFailures())->toBeFalse();

    $this->actingAs($administrator)->put(route('project.integrations.update'), [
        ...$channels,
        'alert_billing_webhook_failures_per_hour' => '5',
        'alert_billing_payment_failed_enabled' => '1',
    ])->assertSessionHasNoErrors();

    expect($settings->alertBillingWebhookFailuresPerHour())->toBe(5)
        ->and($settings->shouldAlertBillingPaymentFailures())->toBeTrue();

    $this->actingAs($administrator)->get(route('project.integrations.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.alert_billing_webhook_failures_per_hour', 5)
            ->where('project.alert_billing_payment_failed_enabled', true)
            ->where('events', fn ($events): bool => collect($events)->contains('billing.webhook_failures') && collect($events)->contains('billing.payment_failed')));

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_billing_webhook_failures_per_hour' => '0'])
        ->assertSessionHasErrors('alert_billing_webhook_failures_per_hour');
});

it('raises the billing webhook rules per provider once per hour, only when they are on (#178)', function () {
    $project = Project::factory()->create();
    $billing = fn (int $paymentFailed = 0): array => ['handledCount' => 0, 'paymentFailedCount' => $paymentFailed, 'paymentActionRequiredCount' => 0, 'subscriptionCanceledCount' => 0];
    alertRuntimeRow($project, 'billingWebhook', ['provider' => 'stripe', 'eventType' => 'invoice.paid'], 10, 4, $billing());
    alertRuntimeRow($project, 'billingWebhook', ['provider' => 'stripe', 'eventType' => 'invoice.payment_failed'], 3, 1, $billing(3));
    alertRuntimeRow($project, 'billingWebhook', ['provider' => 'paddle', 'eventType' => 'transaction.completed'], 8, 2, $billing());

    $this->artisan('excubia:evaluate-runtime-alerts')->expectsOutputToContain('No runtime alert rule is on')->assertSuccessful();

    app(SettingsRepositoryService::class)->save(['alert_billing_webhook_failures_per_hour' => 5, 'alert_billing_payment_failed_enabled' => true]);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    // Paddle failed twice, under the threshold of 5; Stripe failed 5 times and reported 3 failed payments.
    expect(AlertLog::query()->orderBy('id')->get()->map(fn (AlertLog $log): string => "{$log->event}|{$log->subject}")->all())->toBe([
        'billing.webhook_failures|billing-webhooks:stripe',
        'billing.payment_failed|billing-payments:stripe',
    ])
        ->and(AlertLog::query()->where('event', 'billing.payment_failed')->sole()->summary)->toBe('stripe: 3 failed payments in the last hour')
        ->and(AlertEventEnum::BillingWebhookFailures->defaultSeverity()->value)->toBe('high');
});

it('saves the failed-login rule in Settings → Integrations, off by default (#180)', function () {
    $administrator = controlsAdmin();
    $filter = ['minimum_severity' => 'high', 'event_types' => ['finding.new']];
    $channels = ['channels' => ['webhook' => $filter, 'slack' => $filter, 'telegram' => $filter]];
    $settings = app(SettingsRepositoryService::class);

    expect($settings->alertAuthFailedLoginsPerHour())->toBeNull();

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_auth_failed_logins_per_hour' => '50'])
        ->assertSessionHasNoErrors();

    expect($settings->alertAuthFailedLoginsPerHour())->toBe(50);

    $this->actingAs($administrator)->get(route('project.integrations.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.alert_auth_failed_logins_per_hour', 50)
            ->where('events', fn ($events): bool => collect($events)->contains('auth.failed_login_spike')));

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_auth_failed_logins_per_hour' => '0'])
        ->assertSessionHasErrors('alert_auth_failed_logins_per_hour');

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_auth_failed_logins_per_hour' => ''])
        ->assertSessionHasNoErrors();

    expect($settings->alertAuthFailedLoginsPerHour())->toBeNull();
});

it('raises the failed-login rule per guard once per hour, only when it is on (#180)', function () {
    $project = Project::factory()->create();
    $auth = fn (int $logins = 0, int $lockouts = 0): array => ['loginCount' => $logins, 'lockoutCount' => $lockouts, 'tokenAuthenticationCount' => 0];
    alertRuntimeRow($project, 'auth', ['guard' => 'web'], 60, 50, $auth(10, 3));
    alertRuntimeRow($project, 'auth', ['guard' => 'admin'], 25, 20, $auth(5));
    alertRuntimeRow($project, 'auth', ['guard' => 'sanctum'], 500, 0, $auth());

    $this->artisan('excubia:evaluate-runtime-alerts')->expectsOutputToContain('No runtime alert rule is on')->assertSuccessful();

    app(SettingsRepositoryService::class)->save(['alert_auth_failed_logins_per_hour' => 50]);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    // web reached 50 failed logins; admin (20) stays under the threshold; sanctum only authenticated tokens.
    expect(AlertLog::query()->get()->map(fn (AlertLog $log): string => "{$log->event}|{$log->subject}")->all())->toBe(['auth.failed_login_spike|auth:web'])
        ->and(AlertLog::query()->sole()->summary)->toBe('guard web: 50 failed logins in the last hour')
        ->and(AlertEventEnum::AuthFailedLoginSpike->defaultSeverity()->value)->toBe('high');
});

it('saves the Scout index failure rule in Settings → Integrations, off by default (#184)', function () {
    $administrator = controlsAdmin();
    $filter = ['minimum_severity' => 'high', 'event_types' => ['finding.new']];
    $channels = ['channels' => ['webhook' => $filter, 'slack' => $filter, 'telegram' => $filter]];
    $settings = app(SettingsRepositoryService::class);

    expect($settings->alertScoutIndexFailuresPerHour())->toBeNull();

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_scout_index_failures_per_hour' => '3'])
        ->assertSessionHasNoErrors();

    expect($settings->alertScoutIndexFailuresPerHour())->toBe(3);

    $this->actingAs($administrator)->get(route('project.integrations.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.alert_scout_index_failures_per_hour', 3)
            ->where('events', fn ($events): bool => collect($events)->contains('scout.index_failures')));

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_scout_index_failures_per_hour' => '0'])
        ->assertSessionHasErrors('alert_scout_index_failures_per_hour');

    $this->actingAs($administrator)->put(route('project.integrations.update'), [...$channels, 'alert_scout_index_failures_per_hour' => ''])
        ->assertSessionHasNoErrors();

    expect($settings->alertScoutIndexFailuresPerHour())->toBeNull();
});

it('raises the Scout index failure rule per model once per hour, only when it is on (#184)', function () {
    $project = Project::factory()->create();
    $records = ['modelCount' => 10];
    // Post: 2 failed index jobs on one engine and 1 failed remove job on another add up to 3.
    alertRuntimeRow($project, 'scout', ['model' => 'App\\Models\\Post', 'engine' => 'meilisearch', 'operation' => 'index'], 20, 2, $records);
    alertRuntimeRow($project, 'scout', ['model' => 'App\\Models\\Post', 'engine' => 'algolia', 'operation' => 'remove'], 5, 1, $records);
    alertRuntimeRow($project, 'scout', ['model' => 'App\\Models\\User', 'engine' => 'meilisearch', 'operation' => 'index'], 20, 2, $records);
    alertRuntimeRow($project, 'scout', ['model' => 'App\\Models\\Tag', 'engine' => 'meilisearch', 'operation' => 'search'], 900, 0, ['modelCount' => 0]);

    $this->artisan('excubia:evaluate-runtime-alerts')->expectsOutputToContain('No runtime alert rule is on')->assertSuccessful();

    app(SettingsRepositoryService::class)->save(['alert_scout_index_failures_per_hour' => 3]);
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();
    $this->artisan('excubia:evaluate-runtime-alerts')->assertSuccessful();

    // Post reached 3 failed jobs; User (2) stays under the threshold; Tag only searched.
    expect(AlertLog::query()->get()->map(fn (AlertLog $log): string => "{$log->event}|{$log->subject}")->all())->toBe(['scout.index_failures|scout:App\\Models\\Post'])
        ->and(AlertLog::query()->sole()->summary)->toBe('App\\Models\\Post: 3 failed Scout index jobs in the last hour')
        ->and(AlertEventEnum::ScoutIndexFailures->defaultSeverity()->value)->toBe('high');
});

it('saves the weekly digest choice on the profile', function () {
    $user = controlsAdmin();

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'locale' => $user->locale ?? 'en',
        'timezone' => $user->timezone ?? 'UTC',
        'has_weekly_digest' => '1',
    ])->assertSessionHasNoErrors();

    expect($user->fresh()->has_weekly_digest)->toBeTrue();
});

it('mails the weekly digest to the users who want it, in their locale', function () {
    Mail::fake();
    $project = Project::factory()->create(['name' => 'Shop']);
    Project::factory()->create(['name' => 'Quiet']);
    Date::setTestNow('2026-11-01 12:00:00');
    controlsReport($project, [['old/package', 'low']]);
    Date::setTestNow('2026-11-09 12:00:00');
    controlsReport($project, [['old/package', 'low'], ['new/package', 'critical'], ['8.2', 'high', 'php-eol']]);
    ExceptionGroup::query()->create([
        'project_id' => $project->id, 'fingerprint' => str_repeat('a', 64), 'environment' => 'production', 'class' => 'RuntimeException',
        'message' => 'secret body', 'frames' => [], 'previous' => [], 'context_kind' => 'request', 'context_name' => 'checkout.store',
        'count' => 12, 'first_seen_at' => Date::now()->subDays(20), 'last_seen_at' => Date::now(), 'status' => 'open',
    ]);
    $project->scheduledTasks()->create([
        'task_id' => str_repeat('b', 64), 'task' => 'artisan reports:send', 'expression' => '0 3 * * *', 'timezone' => 'UTC', 'environments' => [],
    ])->forceFill(['status' => 'missed'])->save();
    Date::setTestNow('2026-11-10 08:00:00');

    $reader = controlsAdmin(RoleEnum::Reader);
    $reader->forceFill(['has_weekly_digest' => true, 'locale' => 'it'])->save();
    controlsAdmin()->forceFill(['has_weekly_digest' => false])->save();

    $this->artisan('excubia:send-digests')->assertSuccessful();

    Mail::assertQueuedCount(1);
    Mail::assertQueued(WeeklyDigestMail::class, function (WeeklyDigestMail $mail) use ($reader): bool {
        $html = $mail->locale('it')->render();
        [$shop] = $mail->projects;

        return $mail->hasTo($reader->email)
            && count($mail->projects) === 1
            && $shop['name'] === 'Shop'
            && $shop['newFindingsCount'] === 2
            && $shop['regressions'] === ['worst severity is now critical']
            && $shop['eol'] === ['Known vulnerability']
            && $shop['exceptions'] === [['class' => 'RuntimeException', 'where' => 'checkout.store', 'count' => 12]]
            && $shop['schedule'] === [['task' => 'artisan reports:send', 'status' => 'missed']]
            && str_contains($html, 'Nuovi problemi')
            && str_contains($html, 'Saltato')
            && ! str_contains($html, 'secret body');
    });
});

it('sends no digest when nothing happened', function () {
    Mail::fake();
    controlsAdmin()->forceFill(['has_weekly_digest' => true])->save();
    Project::factory()->create();

    $this->artisan('excubia:send-digests')->assertSuccessful();

    Mail::assertNothingQueued();
});

it('prunes old alert history and ended mutes', function () {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'old');
    AlertMute::query()->create(['project_id' => $project->id, 'event' => 'project.stale', 'until' => Date::now()->addHour()]);
    AlertMute::query()->create(['project_id' => $project->id, 'event' => 'finding.new']);
    Date::setTestNow(Date::now()->addDays(400));
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'new');

    $this->artisan('excubia:prune-telemetry')->assertSuccessful();

    expect(AlertLog::query()->pluck('summary')->all())->toBe(['new'])
        ->and(AlertMute::query()->pluck('event')->all())->toBe(['finding.new']);
});

it('stores the webhook delivery in the same transaction as its alert', function () {
    $project = Project::factory()->create();

    DB::transaction(function () use ($project): void {
        app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');

        // Before the commit: an interrupted process cannot leave a committed alert without its delivery.
        expect(WebhookDelivery::query()->count())->toBe(1);
        Queue::assertNotPushed(SendAlertWebhooksJob::class);
    });

    Queue::assertPushed(SendAlertWebhooksJob::class);
});

it('marks the webhook failed when its endpoint is gone before the delivery is stored', function () {
    $project = Project::factory()->create();
    $alert = AlertLog::query()->create([
        'uuid' => (string) Str::uuid(),
        'project_id' => $project->id,
        'event' => AlertEventEnum::ProjectStale->value,
        'severity' => 'high',
        'summary' => 'no report',
        'status' => AlertLog::QUEUED,
        'deliveries' => ['webhook' => AlertLog::QUEUED],
    ]);
    WebhookEndpoint::query()->sole()->forceFill(['is_active' => false])->save();

    app(AlertWebhookService::class)->send(['id' => $alert->uuid, 'event' => AlertEventEnum::ProjectStale->value]);

    expect($alert->fresh()->deliveries)->toBe(['webhook' => AlertLog::FAILED]);
    Queue::assertNotPushed(SendAlertWebhooksJob::class);
});

it('marks the webhook failed for alerts whose endpoint was cleared before the delivery went out', function () {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');

    app(SaveAlertWebhookAction::class)->execute(null, User::factory()->create());

    expect(AlertLog::query()->sole()->deliveries)->toBe(['webhook' => AlertLog::FAILED]);
});

it('marks the webhook failed for alerts whose body the daily prune expires, even when the same run deletes the delivery', function (bool $isPastDeliveryRetention) {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    // Past the body retention; and, for the second case, past the 90-day row retention too, so
    // the prune exhausts and deletes the delivery in one run.
    DB::table('webhook_deliveries')->update(array_filter([
        'payload_expires_at' => Date::now()->subMinute(),
        'created_at' => $isPastDeliveryRetention ? Date::now()->subDays(100) : null,
    ]));
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'outbound:prune-deliveries'));

    $prune->callBeforeCallbacks(app());
    $this->artisan('outbound:prune-deliveries')->assertSuccessful();
    $prune->callAfterCallbacks(app());

    expect(AlertLog::query()->sole()->deliveries)->toBe(['webhook' => AlertLog::FAILED]);
})->with([
    'body expired' => [false],
    'body and row expired' => [true],
]);

it('marks the webhook failed for an alert whose delivery a direct prune run already deleted', function () {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    DB::table('webhook_deliveries')->update(['payload_expires_at' => Date::now()->subMinute(), 'created_at' => Date::now()->subDays(100)]);

    // Run by hand, without the scheduler's callbacks: the prune exhausts and deletes the row.
    $this->artisan('outbound:prune-deliveries')->assertSuccessful();

    expect(WebhookDelivery::query()->count())->toBe(0);

    app(ReconcileAlertWebhookHistoryAction::class)->execute();

    expect(AlertLog::query()->sole()->deliveries)->toBe(['webhook' => AlertLog::FAILED]);
});

it('commits a scheduled alert only together with its webhook delivery', function () {
    $project = Project::factory()->create(['last_report_at' => Date::now()->subDays(30)]);
    WebhookDelivery::creating(fn () => throw new RuntimeException('delivery store down'));

    expect(fn () => $this->artisan('excubia:alert-stale'))->toThrow(RuntimeException::class);

    expect(AlertLog::query()->count())->toBe(0)
        ->and($project->fresh()->stale_alerted_at)->toBeNull();
});

it('waits for a concurrent save instead of creating a second webhook endpoint', function () {
    // The lock's wait is measured on the clock: a frozen one would wait forever.
    Date::setTestNow();
    $concurrentSave = Cache::lock(SaveAlertWebhookAction::LOCK, 10);
    $concurrentSave->get();

    try {
        expect(fn () => app(SaveAlertWebhookAction::class)->execute('https://93.184.216.34/other', User::factory()->create()))
            ->toThrow(LockTimeoutException::class);
    } finally {
        $concurrentSave->release();
    }

    expect(WebhookEndpoint::query()->sole()->url)->toBe('https://93.184.216.34/excubia');
});

it('stores the private-host flag of the webhook endpoint explicitly, from the strict opt-in', function () {
    expect(WebhookEndpoint::query()->sole()->allow_private_hosts)->toBeFalse();

    config(['outbound.ssrf.allow_private_hosts' => true]);
    app(SaveAlertWebhookAction::class)->execute('https://93.184.216.34/excubia', User::factory()->create());

    expect(WebhookEndpoint::query()->sole()->allow_private_hosts)->toBeTrue();
});

it('rotates the signing secret of a disabled endpoint, and refuses past the secret limit with a message', function () {
    WebhookEndpoint::query()->sole()->forceFill(['is_active' => false])->save();
    $admin = controlsAdmin();

    expect(app(IssueAlertWebhookSecretAction::class)->execute($admin)['reason'] ?? null)->toBe('rotated');

    // Four signing secrets at most: the primary and three still in their grace period.
    $this->actingAs($admin)->post(route('project.integrations.webhook-secret'));
    $this->actingAs($admin)->post(route('project.integrations.webhook-secret'));
    $this->actingAs($admin)->post(route('project.integrations.webhook-secret'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertInertiaFlash('toast.type', 'error');
});

it('writes mutes and maintenance windows to the activity log with the acting user', function () {
    $project = Project::factory()->create();
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectStale, $project, 'no report');
    $admin = controlsAdmin();

    $this->actingAs($admin)->post(route('projects.alert-mutes.store', $project), ['alert_id' => AlertLog::query()->value('id'), 'scope' => 'rule', 'duration' => '24h']);
    $mute = AlertMute::query()->sole();
    $this->actingAs($admin)->delete(route('projects.alert-mutes.destroy', [$project, $mute]));
    $this->actingAs($admin)->post(route('projects.maintenance-windows.store', $project), ['name' => 'Nightly', 'recurrence' => 'weekly', 'timezone' => 'UTC', 'weekdays' => [1], 'start_time' => '02:00', 'duration_minutes' => 30]);
    $window = MaintenanceWindow::query()->sole();
    $this->actingAs($admin)->delete(route('projects.maintenance-windows.destroy', [$project, $window]));

    // #431: silencing alerts left no trace in the audit trail.
    $audit = Activity::query()->whereIn('event', ['alert_muted', 'alert_unmuted', 'maintenance_window_created', 'maintenance_window_deleted'])->orderBy('id')->get();

    expect($audit->pluck('event')->all())->toBe(['alert_muted', 'alert_unmuted', 'maintenance_window_created', 'maintenance_window_deleted'])
        ->and($audit->pluck('causer_id')->unique()->all())->toBe([(string) $admin->id])
        // On the project, so the activity log shows them only to those who may see it.
        ->and($audit->pluck('subject_type')->unique()->all())->toBe([$project->getMorphClass()])
        ->and($audit->pluck('subject_id')->unique()->all())->toBe([(string) $project->id])
        ->and($audit->first()->properties['event'])->toBe('project.stale')
        ->and($audit->take(2)->pluck('properties.alert_mute_id')->all())->toBe([$mute->public_id, $mute->public_id])
        ->and($audit->slice(2)->pluck('properties.maintenance_window_id')->all())->toBe([$window->public_id, $window->public_id])
        // No free text (window name) in the retained metadata.
        ->and($audit->pluck('properties')->flatten()->all())->not->toContain('Nightly');

    // An auditor who cannot see the project does not see its entries.
    Role::findOrCreate('auditor')->givePermissionTo(PermissionEnum::CanShowActivityLogs->value);
    $project->update(['visibility' => ProjectVisibilityEnum::Admins]);
    $auditor = assignTestRole(User::factory()->create(), 'auditor');
    $this->actingAs($auditor)->get(route('activity-logs.index'))
        ->assertInertia(fn ($page) => $page->where('activityLogs.data', fn ($rows) => collect($rows)->whereIn('event', ['alert_muted', 'maintenance_window_created'])->isEmpty()));
});

it('queues eligible subscribers after a complete batch of filtered subscribers', function () {
    User::factory()->count(201)->create(['has_alert_in_app' => true, 'has_alert_emails' => false]);
    $recipient = controlsAdmin(RoleEnum::Reader);
    $recipient->forceFill(['has_alert_in_app' => true, 'has_alert_emails' => false])->save();
    $project = Project::factory()->create();

    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::FindingNew, $project, 'New finding', severity: SeverityEnum::Critical);

    $deliveries = AlertLog::query()->where('event', AlertEventEnum::FindingNew->value)->sole()->deliveries;
    expect(array_values(array_filter(array_keys($deliveries), fn (string $channel): bool => str_starts_with($channel, DeliverAlertJob::APP.':'))))
        ->toBe([DeliverAlertJob::APP.':'.$recipient->id]);
});
