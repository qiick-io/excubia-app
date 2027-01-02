<?php

declare(strict_types=1);

use App\Actions\DownsampleRuntimeAction;
use App\Actions\PruneTelemetryAction;
use App\Actions\StorePushedExceptionsAction;
use App\Actions\StorePushedRuntimeAction;
use App\Data\TimeRangeData;
use App\Enums\RoleEnum;
use App\Models\ExceptionGroup;
use App\Models\ExceptionOccurrence;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\ProjectRuntimeService;
use App\Services\ProjectTelemetryService;
use App\Services\SettingsRepositoryService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The time range picker of the runtime, exceptions and schedule tabs (#113): `?range=` picks the
 * window and the chart bucket, sums are per bucket in SQL, deploy markers follow the range, and
 * each exception group has its occurrences per bucket.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2026-11-05 12:30:00');
    $this->project = Project::factory()->create(['slug' => 'shop']);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));
});

function rangeRequest(Project $project, string $bucket, int $count, int $errors = 0, float $sampleRate = 1): void
{
    RuntimeAggregate::query()->create([
        'project_id' => $project->id,
        'type' => 'request',
        'bucket' => $bucket,
        'sample_rate' => $sampleRate,
        'dimension_key' => hash('sha256', $bucket.$errors.$sampleRate),
        'dimensions' => ['route' => 'home', 'method' => 'GET', 'statusClass' => $errors > 0 ? '5xx' : '2xx'],
        'count' => $count,
        'error_count' => $errors,
        'total_ms' => $count * 10,
        'max_ms' => 50,
    ]);
}

/**
 * One request series of a status class with a latency histogram (#251, #246).
 *
 * @param  list<int>  $histogram  counts per core histogram bucket (≤5, ≤10, ≤25, ≤50, ≤100 ms, …)
 */
function rangeStatusRequest(Project $project, string $bucket, string $statusClass, int $count, int $totalMs, int $maxMs, array $histogram, float $sampleRate = 1): void
{
    RuntimeAggregate::query()->create([
        'project_id' => $project->id,
        'type' => 'request',
        'bucket' => $bucket,
        'sample_rate' => $sampleRate,
        'dimension_key' => hash('sha256', $bucket.$statusClass.$sampleRate),
        'dimensions' => ['route' => 'home', 'method' => 'GET', 'statusClass' => $statusClass],
        'count' => $count,
        'error_count' => $statusClass === '5xx' ? $count : 0,
        'total_ms' => $totalMs,
        'max_ms' => $maxMs,
        'histogram' => array_pad($histogram, 12, 0),
    ]);
}

/**
 * An exceptions group as excubia-core pushes it.
 *
 * @return array<string, mixed>
 */
function rangeExceptionGroup(string $fingerprint, int $count, string $lastSeen): array
{
    return [
        'class' => 'RuntimeException',
        'fingerprint' => str_repeat($fingerprint, 64),
        'message' => 'Payment failed',
        'frames' => [],
        'previous' => [],
        'context' => ['kind' => 'request', 'name' => 'checkout.store'],
        'environment' => 'production',
        'count' => $count,
        'firstSeen' => '2026-10-20T08:00:00Z',
        'lastSeen' => $lastSeen,
    ];
}

it('matches a dashboard period inside the runtime bounds after the first hour has been consolidated', function (): void {
    $sample = [
        'type' => 'request', 'sampleRate' => 1, 'route' => 'checkout', 'method' => 'POST', 'statusClass' => '2xx',
        'errorCount' => 0, 'totalMs' => 40, 'maxMs' => 30,
    ];
    $samples = [
        [...$sample, 'bucket' => '2026-11-04T12:30:00Z', 'count' => 42],
        [...$sample, 'bucket' => '2026-10-29T11:59:00Z', 'count' => 100],
        [...$sample, 'bucket' => '2026-10-29T12:05:00Z', 'count' => 3],
        [...$sample, 'bucket' => '2026-10-29T12:50:00Z', 'count' => 5],
    ];
    app(StorePushedRuntimeAction::class)->execute($this->project, Str::uuid()->toString(), $samples);

    $dashboard = route('dashboard', ['project' => 'shop', 'period' => 7]);
    $runtime = route('projects.view', ['shop', 'runtime', 'period' => 7]);
    $this->get($dashboard)->assertInertia(fn (Assert $page) => $page->where('overview.runtime.requests', 47));
    $this->get($runtime)->assertInertia(fn (Assert $page) => $page->where('runtime.requests.count', 47));

    app(DownsampleRuntimeAction::class)->execute(CarbonImmutable::parse('2026-10-29T13:00:00Z'));

    $this->get($dashboard)->assertInertia(fn (Assert $page) => $page->where('overview.runtime.requests', 50));
    $this->get($runtime)
        ->assertInertia(fn (Assert $page) => $page
            ->where('rangeWindow.dashboardPeriod', 7)
            ->where('runtime.requests.count', 50)
            ->has('runtime.requests.routes', 1)
            ->where('runtime.requests.timeline.0.ok', 8)
            ->where('runtime.requests.timeline.24.ok', 42));
});

it('caps dashboard drill-down windows at the maximum and retention and advertises the covered dates', function (int $period, int $retention, string $from, int $requests): void {
    app(SettingsRepositoryService::class)->setMany(['runtime_retention_days' => $retention]);
    rangeRequest($this->project, '2026-10-22 12:29:00', 100);
    rangeRequest($this->project, '2026-10-22 12:30:00', 40);
    rangeRequest($this->project, '2026-11-02 12:29:00', 20);
    rangeRequest($this->project, '2026-11-02 12:30:00', 5);

    $this->get(route('projects.view', ['shop', 'runtime', 'period' => $period]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rangeWindow.dashboardPeriod', $period)
            ->where('rangeWindow.from', $from)
            ->where('rangeWindow.to', '2026-11-05T12:30:00Z')
            ->where('runtime.requests.count', $requests));
})->with([
    'maximum window' => [30, 60, '2026-10-22T12:30:00Z', 65],
    'shorter retention' => [90, 3, '2026-11-02T12:30:00Z', 5],
]);

it('applies the route KPI filters and ordering before limiting the table', function (): void {
    $limit = ProjectRuntimeService::TABLE_LIMIT;
    $sample = ['type' => 'request', 'bucket' => '2026-11-05T12:25:00Z', 'sampleRate' => 1, 'method' => 'GET'];
    $samples = array_map(fn (int $index): array => [
        ...$sample, 'route' => "busy.{$index}", 'statusClass' => '2xx',
        'count' => 10, 'errorCount' => 0, 'totalMs' => 100, 'maxMs' => 10,
    ], range(1, $limit + 1));
    $samples[] = [...$sample, 'route' => 'rare', 'statusClass' => '5xx', 'count' => 1, 'errorCount' => 1, 'totalMs' => 900, 'maxMs' => 900];
    $samples[] = [...$sample, 'route' => 'rare', 'statusClass' => '2xx', 'count' => 1, 'errorCount' => 0, 'totalMs' => 10, 'maxMs' => 10];
    app(StorePushedRuntimeAction::class)->execute($this->project, Str::uuid()->toString(), $samples);
    $scope = ['shop', 'runtime'];

    $this->get(route('projects.view', $scope))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.requests.count', ($limit + 1) * 10 + 2)
            ->has('runtime.requests.routes', $limit)
            ->where('runtime.requests.routes', fn ($routes) => ! collect($routes)->pluck('route')->contains('rare')));
    $this->get(route('projects.view', [...$scope, 'server_errors' => '1']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('runtime.requests.routes', 1)
            ->where('runtime.requests.routes.0.route', 'rare')
            ->where('runtime.requests.routes.0.count', 2));
    foreach (['max_ms', 'average_ms'] as $durationSort) {
        $this->get(route('projects.view', [...$scope, 'route_sort' => $durationSort]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('runtime.requests.routes', $limit)
                ->where('runtime.requests.routes.0.route', 'rare'));
    }
});

it('shows old open exception groups counted by the KPI when the list is opened for all time', function (): void {
    app(StorePushedExceptionsAction::class)->execute($this->project, Str::uuid()->toString(), [
        rangeExceptionGroup('a', 2, '2026-10-20T08:00:00Z'),
        rangeExceptionGroup('b', 1, '2026-10-22T08:00:00Z'),
    ]);
    $this->project->exceptionGroups()->where('fingerprint', str_repeat('b', 64))->update(['status' => 'resolved']);

    $this->get(route('projects.show', 'shop'))
        ->assertInertia(fn (Assert $page) => $page->where('kpiHistory.exceptions.current', 1));
    $this->get(route('projects.view', ['shop', 'exceptions', 'status' => 'open', 'range' => 'all']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.filters.isAllTime', true)
            ->has('exceptionInbox.groups.data', 1)
            ->where('exceptionInbox.groups.data.0.count', 2));
});

it('picks the window and the chart bucket from the range', function (?string $range, int $points, string $first, int $hours) {
    rangeRequest($this->project, '2026-11-05 12:30:00', 4);

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => $range]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', $range === 'forever' || $range === null ? '24h' : $range)
            ->where('runtime.hours', $hours)
            ->has('runtime.requests.timeline', $points)
            ->where('runtime.requests.timeline.0.at', $first)
            ->where('runtime.requests.timeline.'.($points - 1).'.ok', 4));
})->with([
    '1 h by minute' => ['1h', 61, '2026-11-05T11:30:00Z', 1],
    '6 h by 10 minutes' => ['6h', 37, '2026-11-05T06:30:00Z', 6],
    '24 h by hour' => ['24h', 25, '2026-11-04T12:00:00Z', 24],
    '7 d by 6 hours' => ['7d', 29, '2026-10-29T12:00:00Z', 168],
    '14 d by day' => ['14d', 15, '2026-10-22T00:00:00Z', 336],
    'none is 24 h' => [null, 25, '2026-11-04T12:00:00Z', 24],
    'unknown is 24 h' => ['forever', 25, '2026-11-04T12:00:00Z', 24],
]);

it('sums each bucket in SQL across minutes and sample rates and keeps the totals of the range', function () {
    rangeRequest($this->project, '2026-11-01 01:00:00', 10);
    rangeRequest($this->project, '2026-11-01 23:59:00', 5, 5, 0.5);
    rangeRequest($this->project, '2026-11-03 10:00:00', 7);
    rangeRequest($this->project, '2026-10-01 10:00:00', 1000);

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '14d']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.requests.count', 27)
            ->where('runtime.requests.errors', 10)
            ->where('runtime.requests.timeline.10', ['at' => '2026-11-01T00:00:00Z', 'ok' => 10, 'clientErrors' => 0, 'serverErrors' => 10, 'averageMs' => 10, 'p95Ms' => null])
            ->where('runtime.requests.timeline.12.ok', 7));

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '1h']))
        ->assertInertia(fn (Assert $page) => $page->where('runtime.requests.count', 0));
});

it('splits each bucket into 1/2/3xx, 4xx and 5xx with the average and p95 duration (#251, #246)', function () {
    // The 12:00 bucket of the 24 h range: 60 successful, 20 client and 5 server errors (estimated).
    rangeStatusRequest($this->project, '2026-11-05 12:01:00', '2xx', 40, 1600, 90, [0, 0, 20, 20]);
    rangeStatusRequest($this->project, '2026-11-05 12:02:00', '3xx', 20, 200, 10, [0, 20]);
    // Sampled at 0.5: 10 recorded 4xx stand for 20.
    rangeStatusRequest($this->project, '2026-11-05 12:03:00', '4xx', 10, 100, 10, [0, 10], 0.5);
    rangeStatusRequest($this->project, '2026-11-05 12:04:00', '5xx', 5, 4000, 900, [0, 0, 0, 0, 0, 0, 0, 5]);

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '24h']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.requests.timeline.24.ok', 60)
            ->where('runtime.requests.timeline.24.clientErrors', 20)
            ->where('runtime.requests.timeline.24.serverErrors', 5)
            // (1600 + 200 + 100 + 4000) ms over 75 recorded requests.
            ->where('runtime.requests.timeline.24.averageMs', 78.7)
            // 85 estimated requests, cumulative 40 (≤10 ms), 60 (≤25), 80 (≤50), 85 (≤1000): rank
            // 80.75 lies in the 500–1000 ms bucket, 0.75 of its 5 requests in: 500 + 500 × 0.15.
            ->where('runtime.requests.timeline.24.p95Ms', 575)
            // An hour without requests is a gap, not a zero.
            ->where('runtime.requests.timeline.23.averageMs', null)
            ->where('runtime.requests.timeline.23.p95Ms', null));
});

it('marks the deploys of the range on the bucket they fall in', function () {
    rangeRequest($this->project, '2026-11-05 12:00:00', 1);

    foreach (['2026-10-25 09:00:00' => 'v1', '2026-11-05 12:07:00' => 'v2'] as $at => $release) {
        $this->project->healthReports()->create([
            'batch_id' => (string) Str::uuid(),
            'received_at' => $at,
            'generated_at' => $at,
            'release' => $release,
            'deployed_at' => $at,
            'report' => ['schemaVersion' => 1, 'checks' => [], 'upgradePlan' => []],
        ]);
    }

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '1h']))
        ->assertInertia(fn (Assert $page) => $page->where('runtime.deploys', [['release' => 'v2', 'deployedAt' => '2026-11-05T12:07:00Z', 'bucket' => '2026-11-05T12:07:00Z']]));

    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '14d']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.deploys.0.bucket', '2026-10-25T00:00:00Z')
            ->where('runtime.deploys.1.bucket', '2026-11-05T00:00:00Z'));

    $this->get(route('projects.view', ['shop', 'exceptions', 'range' => '6h']))
        ->assertInertia(fn (Assert $page) => $page->where('deploys.0.bucket', '2026-11-05T12:00:00Z'));
});

it('counts the occurrences of each exception group per minute and charts them over the range', function () {
    $store = app(StorePushedExceptionsAction::class);
    $store->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 3, '2026-11-05T12:10:20Z'), rangeExceptionGroup('b', 1, '2026-10-30T08:00:00Z')]);
    $store->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 2, '2026-11-05T12:10:50Z')]);
    $store->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 4, '2026-11-04T09:00:00Z')]);

    $group = ExceptionGroup::query()->where('fingerprint', str_repeat('a', 64))->sole();
    expect($group->count)->toBe(9)
        ->and($group->occurrences()->orderBy('bucket')->get(['bucket', 'count'])->map(fn (ExceptionOccurrence $occurrence): array => [$occurrence->bucket->toDateTimeString(), $occurrence->count])->all())
        ->toBe([['2026-11-04 09:00:00', 4], ['2026-11-05 12:10:00', 5]]);

    $this->get(route('projects.view', ['shop', 'exceptions', 'range' => '1h']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('exceptionInbox.groups.data', 1)
            ->where('exceptionInbox.groups.data.0.count', 9)
            ->where('exceptionInbox.groups.data.0.range_count', 5)
            ->has('exceptionInbox.groups.data.0.timeline', 61)
            ->where('exceptionInbox.groups.data.0.timeline.40', ['at' => '2026-11-05T12:10:00Z', 'count' => 5]));

    $this->get(route('projects.view', ['shop', 'exceptions', 'range' => '14d']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('exceptionInbox.groups.data', 2)
            ->where('exceptionInbox.groups.data.0.range_count', 9)
            ->where('exceptionInbox.groups.data.0.timeline.13.count', 4)
            ->where('exceptionInbox.groups.data.0.timeline.14.count', 5)
            ->where('exceptionInbox.groups.data.1.range_count', 1));

    // The overview keeps every group, without the range fields.
    $this->get(route('projects.show', 'shop'))
        ->assertInertia(fn (Assert $page) => $page->has('exceptions', 2)->missing('exceptions.0.timeline'));
});

it('shows the runs of each scheduled task per outcome over the range', function () {
    $task = ScheduledTask::query()->create([
        'project_id' => $this->project->id,
        'task_id' => str_repeat('c', 64),
        'task' => 'artisan reports:send',
        'expression' => '0 * * * *',
        'timezone' => 'UTC',
        'environments' => [],
    ]);
    $run = fn (string $bucket, string $outcome, int $count, float $sampleRate = 1) => ScheduledTaskRun::query()->create([
        'project_id' => $this->project->id,
        'task_id' => $task->task_id,
        'bucket' => $bucket,
        'outcome' => $outcome,
        'count' => $count,
        'sample_rate' => $sampleRate,
    ]);
    $run('2026-11-05 12:00:00', 'finished', 1);
    $run('2026-11-05 11:00:00', 'failed', 1, 0.5);
    $run('2026-11-02 11:00:00', 'finished', 3);

    $readsOutcomesPerTask = false;
    DB::listen(static function ($query) use (&$readsOutcomesPerTask): void {
        if (str_contains($query->sql, 'scheduled_task_runs') && str_contains($query->sql, 'as runs_finished')) {
            $readsOutcomesPerTask = true;
        }
    });

    $this->get(route('projects.view', ['shop', 'schedule', 'range' => '6h']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('schedule.0.runs', ['finished' => 1, 'failed' => 2, 'skipped' => 0])
            ->has('scheduleTimeline', 37)
            ->where('scheduleTimeline.27', ['at' => '2026-11-05T11:00:00Z', 'finished' => 0, 'failed' => 2, 'skipped' => 0])
            ->where('scheduleTimeline.33.finished', 1));

    $this->get(route('projects.view', ['shop', 'schedule', 'range' => '7d']))
        ->assertInertia(fn (Assert $page) => $page->where('schedule.0.runs.finished', 4));

    expect($readsOutcomesPerTask)->toBeTrue();
});

it('prunes exception occurrences past the exceptions retention', function () {
    app(StorePushedExceptionsAction::class)->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 1, '2026-08-01T00:00:00Z')]);
    app(StorePushedExceptionsAction::class)->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 1, '2026-11-05T00:00:00Z')]);

    app(PruneTelemetryAction::class)->execute(14, 30);

    expect(ExceptionOccurrence::query()->pluck('count')->all())->toBe([1])
        ->and(ExceptionGroup::query()->count())->toBe(1);
});

it('tells an exceptions tab without groups in the range from a project without exceptions', function () {
    $this->get(route('projects.view', ['shop', 'exceptions']))
        ->assertInertia(fn (Assert $page) => $page->where('exceptionInbox.counts.all', 0)->where('hasExceptions', false));

    app(StorePushedExceptionsAction::class)->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 1, '2026-11-01T00:00:00Z')]);

    $this->get(route('projects.view', ['shop', 'exceptions', 'range' => '24h']))
        ->assertInertia(fn (Assert $page) => $page->where('exceptionInbox.counts.all', 0)->where('hasExceptions', true));
});

it('filters before paginating the exception inbox and loads a linked group outside the filter', function () {
    $project = $this->project;
    $createGroup = fn (string $name, string $status): ExceptionGroup => $project->exceptionGroups()->create([
        'fingerprint' => hash('sha256', $name),
        'environment' => 'production',
        'class' => 'RuntimeException',
        'message' => $name,
        'frames' => [],
        'previous' => [],
        'context_kind' => 'request',
        'context_name' => 'checkout',
        'count' => 1,
        'status' => $status,
        'first_seen_at' => '2026-11-05 12:00:00',
        'last_seen_at' => '2026-11-05 12:00:00',
    ]);
    $resolved = $createGroup('Settled order 100%', 'resolved');
    $ignored = $createGroup('Muted order', 'ignored');
    $open = collect(range(1, 105))->map(fn (int $number): ExceptionGroup => $createGroup("Open order {$number}", 'open'));

    $this->get(route('projects.view', ['shop', 'exceptions', 'page' => 2, 'per_page' => 100, 'exception' => $ignored->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.counts.all', 107)
            ->where('exceptionInbox.counts.open', 105)
            ->where('exceptionInbox.groups.total', 105)
            ->has('exceptionInbox.groups.data', 5)
            ->where('exceptionInbox.groups.data.0.id', $open[4]->public_id)
            ->where('linkedException.id', $ignored->public_id));

    $this->get(route('projects.view', ['shop', 'exceptions', 'status' => 'resolved', 'search' => 'ORDER 100%']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.groups.total', 1)
            ->where('exceptionInbox.groups.data.0.id', $resolved->public_id));

    $this->get(route('projects.view', ['shop', 'exceptions', 'status' => 'ignored']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.groups.total', 1)
            ->where('exceptionInbox.groups.data.0.id', $ignored->public_id));

    $other = Project::factory()->create();
    $ignored->forceFill(['project_id' => $other->id])->save();
    $this->get(route('projects.view', ['shop', 'exceptions', 'exception' => $ignored->public_id]))
        ->assertInertia(fn (Assert $page) => $page->where('linkedException', null));
});

it('caps the environment options of the exception inbox and keeps the chosen ones', function () {
    $groups = array_map(fn (int $index): array => ['public_id' => (string) Str::uuid7(), 'project_id' => $this->project->id, 'fingerprint' => hash('sha256', (string) $index),
        'environment' => sprintf('env-%03d', $index), 'class' => 'RuntimeException', 'message' => 'Boom', 'frames' => '[]', 'previous' => '[]', 'context_kind' => 'request',
        'context_name' => 'checkout', 'count' => 1, 'status' => 'open', 'first_seen_at' => '2026-11-05 12:00:00', 'last_seen_at' => '2026-11-05 12:00:00'], range(1, ProjectTelemetryService::ENVIRONMENT_OPTION_LIMIT + 1));
    ExceptionGroup::query()->insert($groups);
    $last = sprintf('env-%03d', ProjectTelemetryService::ENVIRONMENT_OPTION_LIMIT + 1);

    // The environment past the cap stays offered while it is chosen.
    $this->get(route('projects.view', ['shop', 'exceptions', 'environment' => $last]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('exceptionInbox.environments', ProjectTelemetryService::ENVIRONMENT_OPTION_LIMIT + 1)
            ->where('exceptionInbox.environments.'.ProjectTelemetryService::ENVIRONMENT_OPTION_LIMIT, $last)
            ->where('exceptionInbox.groups.total', 1));
    $this->get(route('projects.view', ['shop', 'exceptions']))
        ->assertInertia(fn (Assert $page) => $page->has('exceptionInbox.environments', ProjectTelemetryService::ENVIRONMENT_OPTION_LIMIT));
});

it('filters the exception inbox by environment and where it was thrown, and lists the environments', function () {
    $project = $this->project;
    $createGroup = fn (string $name, string $environment, string $kind): ExceptionGroup => $project->exceptionGroups()->create([
        'fingerprint' => hash('sha256', $name),
        'environment' => $environment,
        'class' => 'RuntimeException',
        'message' => $name,
        'frames' => [],
        'previous' => [],
        'context_kind' => $kind,
        'context_name' => 'checkout',
        'count' => 1,
        'status' => 'open',
        'first_seen_at' => '2026-11-05 12:00:00',
        'last_seen_at' => '2026-11-05 12:00:00',
    ]);
    $productionRequest = $createGroup('Production request', 'production', 'request');
    $createGroup('Production job', 'production', 'job');
    $stagingJob = $createGroup('Staging job', 'staging', 'job');

    $this->get(route('projects.view', ['shop', 'exceptions', 'environment' => 'production', 'where' => 'request,bogus']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.groups.total', 1)
            ->where('exceptionInbox.groups.data.0.id', $productionRequest->public_id)
            ->where('exceptionInbox.filters.environments', ['production'])
            ->where('exceptionInbox.filters.where', ['request'])
            ->where('exceptionInbox.environments', ['production', 'staging'])
            // The counts of the saved views ignore the filters.
            ->where('exceptionInbox.counts.open', 3)
            ->missing('kpiHistory.exceptions'));

    $this->get(route('projects.view', ['shop', 'exceptions', 'environment' => 'staging,', 'where' => 'job']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exceptionInbox.groups.total', 1)
            ->where('exceptionInbox.groups.data.0.id', $stagingJob->public_id));
});

it('reads a custom range from the URL with its window and bucket (#247)', function () {
    // Now is 2026-11-05 12:30 UTC; per-minute rows are kept 48 hours.
    rangeRequest($this->project, '2026-11-05 09:15:00', 4);
    rangeRequest($this->project, '2026-11-05 11:59:00', 6);
    rangeRequest($this->project, '2026-11-05 12:05:00', 100);

    $this->get(route('projects.view', ['shop', 'runtime', 'from' => '2026-11-05T09:00:00Z', 'to' => '2026-11-05T12:00:00Z']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', 'custom')
            ->where('rangeWindow', ['value' => 'custom', 'from' => '2026-11-05T09:00:00Z', 'to' => '2026-11-05T12:00:00Z', 'bucketSeconds' => 600, 'earliest' => '2026-10-22T12:30:00Z'])
            // 3 hours by 10 minutes; the request at 12:05, after `to`, is left out.
            ->has('runtime.requests.timeline', 18)
            ->where('runtime.requests.count', 10)
            ->where('runtime.hours', 3));
});

it('picks the custom bucket by length, hourly beyond the per-minute window (#247)', function (string $from, string $to, int $bucketSeconds) {
    $now = CarbonImmutable::parse('2026-11-05 12:30:00', 'UTC');

    expect(TimeRangeData::custom($from, $to, $now, 14, 48)?->bucketSeconds)->toBe($bucketSeconds);
})->with([
    '1 hour by minute' => ['2026-11-05T10:00:00Z', '2026-11-05T11:00:00Z', 60],
    '6 hours by 10 minutes' => ['2026-11-05T04:00:00Z', '2026-11-05T10:00:00Z', 600],
    '1 day by hour' => ['2026-11-04T10:00:00Z', '2026-11-05T10:00:00Z', 3600],
    '1 hour 3 days ago is hourly' => ['2026-11-02T10:00:00Z', '2026-11-02T11:00:00Z', 3600],
    '7 days by 6 hours' => ['2026-10-29T10:00:00Z', '2026-11-05T10:00:00Z', 21600],
    '10 days by day' => ['2026-10-26T10:00:00Z', '2026-11-05T10:00:00Z', 86400],
]);

it('falls back to the preset for an invalid custom range (#247)', function (array $query) {
    $this->get(route('projects.view', ['shop', 'runtime', 'range' => '6h', ...$query]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', '6h')
            ->where('rangeWindow.value', '6h'));
})->with([
    'to before from' => [['from' => '2026-11-05T10:00:00Z', 'to' => '2026-11-05T09:00:00Z']],
    'longer than 14 days' => [['from' => '2026-10-20T00:00:00Z', 'to' => '2026-11-05T00:00:00Z']],
    'before the retention' => [['from' => '2026-10-01T00:00:00Z', 'to' => '2026-10-02T00:00:00Z']],
    'not a date' => [['from' => 'yesterday-ish', 'to' => 'nope']],
    'only from' => [['from' => '2026-11-05T10:00:00Z']],
]);

it('clamps a custom range ending in the future to now (#247)', function () {
    $range = TimeRangeData::custom('2026-11-05T11:00:00Z', '2026-11-06T00:00:00Z', CarbonImmutable::parse('2026-11-05 12:30:00', 'UTC'), 14, 48);

    expect($range?->until->toIso8601ZuluString())->toBe('2026-11-05T12:29:59Z')
        ->and($range?->bucketSeconds)->toBe(60);
});

it('gives the overview its Application data over the range (#250)', function () {
    $store = app(StorePushedExceptionsAction::class);
    $store->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('a', 3, '2026-11-05T12:10:20Z'), rangeExceptionGroup('b', 1, '2026-11-05T11:05:00Z')]);
    $store->execute($this->project, (string) Str::uuid(), [rangeExceptionGroup('c', 7, '2026-11-01T08:00:00Z')]);

    foreach ([['processed', 12], ['failed', 2]] as [$outcome, $count]) {
        RuntimeAggregate::query()->create([
            'project_id' => $this->project->id,
            'type' => 'job',
            'bucket' => '2026-11-05 12:05:00',
            'sample_rate' => 1,
            'dimension_key' => hash('sha256', $outcome),
            'dimensions' => ['job' => 'App\\Jobs\\SendInvoiceJob', 'queue' => 'default', 'connection' => 'redis', 'outcome' => $outcome],
            'count' => $count,
            'error_count' => $outcome === 'failed' ? $count : 0,
            'total_ms' => $count * 100,
            'max_ms' => 300,
        ]);
    }

    $this->get(route('projects.show', 'shop'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('rangeWindow.value', '24h')
            // 24 h by hour: the 12:00 bucket is the last of 25.
            ->has('exceptionsOverview.timeline', 25)
            ->where('exceptionsOverview.timeline.24.count', 3)
            ->where('exceptionsOverview.timeline.23.count', 1)
            // Seen most in the range first; the group of 1 Nov is outside it.
            ->has('exceptionsOverview.top', 2)
            ->where('exceptionsOverview.top.0.range_count', 3)
            ->missing('exceptionsOverview.top.0.timeline')
            ->where('overviewRuntime.jobTimeline.24', ['at' => '2026-11-05T12:00:00Z', 'processed' => 12, 'failed' => 2]));

    // The tabs do not compute it.
    $this->get(route('projects.view', ['shop', 'runtime']))
        ->assertInertia(fn (Assert $page) => $page->where('exceptionsOverview', null));
});
