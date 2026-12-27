<?php

declare(strict_types=1);

use App\Actions\RevokeProjectTokenAction;
use App\Actions\RotateProjectTokenAction;
use App\Actions\UpdateExceptionStatusAction;
use App\Enums\ExceptionStatusEnum;
use App\Enums\RoleEnum;
use App\Enums\RuntimeTypeEnum;
use App\Http\Requests\StorePushedRuntimeRequest;
use App\Models\ExceptionGroup;
use App\Models\ExceptionOccurrence;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * `POST /api/v1/runtime` (#48) and `POST /api/v1/exceptions` (#49): runtime aggregates and masked
 * exception groups pushed by `excubia:push-runtime`, authenticated by the project token, stored
 * once per batchId and additive across batches.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Date::setTestNow('2026-11-05 12:00:00');
});

/**
 * @return array{0: Project, 1: string}
 */
function telemetryProject(): array
{
    $project = Project::factory()->create();

    return [$project, app(RotateProjectTokenAction::class)->execute($project)];
}

/**
 * @param  list<array<string, mixed>>  $aggregates
 * @return array<string, mixed>
 */
function runtimeEnvelope(array $aggregates = []): array
{
    return [
        'protocolVersion' => 1,
        'type' => 'runtime',
        'batchId' => (string) Str::uuid(),
        'sentAt' => '2026-11-05T11:59:00Z',
        'runtime' => ['bucketSeconds' => 60, 'aggregates' => $aggregates ?: [
            ['type' => 'request', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'route' => 'projects.show', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 10, 'errorCount' => 0, 'totalMs' => 1200.5, 'maxMs' => 340.2],
            ['type' => 'request', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'route' => 'projects.show', 'method' => 'GET', 'statusClass' => '5xx', 'count' => 1, 'errorCount' => 1, 'totalMs' => 90, 'maxMs' => 90],
            ['type' => 'slowQuery', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'sql' => 'select * from users where id = ?', 'connection' => 'pgsql', 'count' => 2, 'errorCount' => 0, 'totalMs' => 2400, 'maxMs' => 1500],
            ['type' => 'job', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 0.5, 'job' => 'App\\Jobs\\SendReport', 'queue' => 'default', 'connection' => 'redis', 'outcome' => 'failed', 'count' => 1, 'errorCount' => 1, 'totalMs' => 30, 'maxMs' => 30],
            ['type' => 'scheduledTask', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'task' => 'excubia:push', 'outcome' => 'finished', 'count' => 1, 'errorCount' => 0, 'totalMs' => 800, 'maxMs' => 800],
            ['type' => 'outgoingHttp', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'host' => 'api.github.com', 'statusClass' => '2xx', 'count' => 3, 'errorCount' => 0, 'totalMs' => 600, 'maxMs' => 250],
        ]],
    ];
}

/**
 * @return array<string, mixed>
 */
function exceptionGroupPayload(array $overrides = []): array
{
    return array_replace([
        'class' => 'Illuminate\\Database\\QueryException',
        'fingerprint' => str_repeat('a', 64),
        'message' => 'SQLSTATE[23505]: duplicate key value for [email]',
        'frames' => [['file' => 'app/Actions/CreateUserAction.php', 'line' => 42, 'function' => 'App\\Actions\\CreateUserAction::execute', 'inApp' => true]],
        'previous' => ['PDOException'],
        'context' => ['kind' => 'request', 'name' => 'users.store'],
        'environment' => 'production',
        'count' => 3,
        'firstSeen' => '2026-11-05T11:00:00Z',
        'lastSeen' => '2026-11-05T11:30:00Z',
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $groups
 * @return array<string, mixed>
 */
function exceptionsEnvelope(array $groups): array
{
    return ['protocolVersion' => 1, 'type' => 'exceptions', 'batchId' => (string) Str::uuid(), 'sentAt' => '2026-11-05T11:59:00Z', 'exceptions' => ['groups' => $groups]];
}

it('stores a runtime batch per type and series', function () {
    [$project, $token] = telemetryProject();

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope(), ['Authorization' => "Bearer {$token}"])
        ->assertCreated()
        ->assertJson(['status' => 'stored']);

    expect($project->runtimeAggregates()->count())->toBe(6);

    $failedJob = $project->runtimeAggregates()->where('type', RuntimeTypeEnum::Job->value)->sole();
    expect($failedJob->sample_rate)->toBe(0.5)
        ->and($failedJob->dimensions)->toBeSameJson(['job' => 'App\\Jobs\\SendReport', 'queue' => 'default', 'connection' => 'redis', 'outcome' => 'failed'])
        ->and($failedJob->bucket->toIso8601ZuluString())->toBe('2026-11-05T11:58:00Z');
});

it('adds aggregates of the same series across batches and keeps a repeated batchId once', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    $first = runtimeEnvelope([['type' => 'request', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'route' => 'home', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 4, 'errorCount' => 0, 'totalMs' => 100, 'maxMs' => 40]]);
    $second = runtimeEnvelope([['type' => 'request', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'route' => 'home', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 6, 'errorCount' => 0, 'totalMs' => 300, 'maxMs' => 90]]);

    $this->postJson(route('api.v1.runtime.store'), $first, $headers)->assertCreated();
    $this->postJson(route('api.v1.runtime.store'), $first, $headers)->assertOk()->assertJson(['status' => 'duplicate']);
    $this->postJson(route('api.v1.runtime.store'), $second, $headers)->assertCreated();

    $series = RuntimeAggregate::query()->sole();
    expect([$series->count, $series->total_ms, $series->max_ms])->toBe([10, 400.0, 90.0]);
});

it('rejects runtime pushes with a wrong token, an unknown protocol or invalid aggregates', function () {
    [$project, $token] = telemetryProject();

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope())->assertUnauthorized();
    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope(), ['Authorization' => 'Bearer excubia_wrong'])->assertUnauthorized();

    $this->postJson(route('api.v1.runtime.store'), [...runtimeEnvelope(), 'protocolVersion' => 2], ['Authorization' => "Bearer {$token}"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('protocolVersion');

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([['type' => 'request', 'bucket' => '2026-11-05T11:58:30Z', 'sampleRate' => 1, 'route' => 'home', 'method' => 'GET', 'statusClass' => '6xx', 'count' => 1, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1]]), ['Authorization' => "Bearer {$token}"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('runtime.aggregates.0.bucket')
        // A status class core may add later is no reason to reject the batch (#169).
        ->assertJsonMissingValidationErrors('runtime.aggregates.0.statusClass');

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([['type' => 'job', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'job' => 'X', 'count' => 1, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1]]), ['Authorization' => "Bearer {$token}"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['runtime.aggregates.0.queue', 'runtime.aggregates.0.outcome']);

    app(RevokeProjectTokenAction::class)->execute($project);
    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope(), ['Authorization' => "Bearer {$token}"])->assertUnauthorized();

    expect(RuntimeAggregate::query()->count())->toBe(0);
});

it('never stores a first time after the last one', function () {
    [$project, $token] = telemetryProject();

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['firstSeen' => '2026-11-05T11:40:00Z', 'lastSeen' => '2026-11-05T11:30:00Z'])]), ['Authorization' => "Bearer {$token}"])
        ->assertCreated();

    expect($project->exceptionGroups()->sole()->first_seen_at->toIso8601ZuluString())->toBe('2026-11-05T11:30:00Z');
});

it('stores exception groups by fingerprint and environment, additive across batches', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(), exceptionGroupPayload(['environment' => 'staging', 'count' => 1])]), $headers)
        ->assertCreated();

    $later = exceptionsEnvelope([exceptionGroupPayload(['count' => 2, 'firstSeen' => '2026-11-05T10:00:00Z', 'lastSeen' => '2026-11-05T11:50:00Z', 'context' => ['kind' => 'job', 'name' => 'App\\Jobs\\Import'], 'message' => 'a newer message'])]);
    $this->postJson(route('api.v1.exceptions.store'), $later, $headers)->assertCreated();
    $this->postJson(route('api.v1.exceptions.store'), $later, $headers)->assertOk()->assertJson(['status' => 'duplicate']);

    expect($project->exceptionGroups()->count())->toBe(2);

    $production = $project->exceptionGroups()->where('environment', 'production')->sole();
    expect($production->count)->toBe(5)
        ->and($production->first_seen_at->toIso8601ZuluString())->toBe('2026-11-05T10:00:00Z')
        ->and($production->last_seen_at->toIso8601ZuluString())->toBe('2026-11-05T11:50:00Z')
        ->and($production->context_kind)->toBe('job')
        ->and($production->message)->toBe('SQLSTATE[23505]: duplicate key value for [email]')
        ->and($production->frames[0]['file'])->toBe('app/Actions/CreateUserAction.php')
        ->and($production->status)->toBe(ExceptionStatusEnum::Open)
        ->and($production->openChanges()->pluck('delta')->all())->toBe([1]);
});

it('reopens a resolved exception group and keeps an ignored one ignored', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(), exceptionGroupPayload(['fingerprint' => str_repeat('b', 64)])]), $headers)->assertCreated();

    $updateStatus = app(UpdateExceptionStatusAction::class);
    $updateStatus->execute($project->exceptionGroups()->where('fingerprint', str_repeat('a', 64))->sole(), ExceptionStatusEnum::Resolved);
    $updateStatus->execute($project->exceptionGroups()->where('fingerprint', str_repeat('b', 64))->sole(), ExceptionStatusEnum::Ignored);

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(), exceptionGroupPayload(['fingerprint' => str_repeat('b', 64)])]), $headers)->assertCreated();

    $reopened = $project->exceptionGroups()->where('fingerprint', str_repeat('a', 64))->sole();
    $ignored = $project->exceptionGroups()->where('fingerprint', str_repeat('b', 64))->sole();

    expect($reopened)
        ->status->toBe(ExceptionStatusEnum::Open)
        ->resolved_at->toBeNull()
        ->and($reopened->openChanges()->orderBy('id')->pluck('delta')->all())->toBe([1, -1, 1])
        ->and($ignored->status)->toBe(ExceptionStatusEnum::Ignored)
        ->and($ignored->openChanges()->orderBy('id')->pluck('delta')->all())->toBe([1, -1]);
});

it('rejects invalid or oversized exception pushes', function () {
    [, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['fingerprint' => 'short', 'context' => ['kind' => 'cli', 'name' => 'x']])]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('exceptions.groups.0.fingerprint')
        // A context kind core may add later is no reason to reject the batch (#169).
        ->assertJsonMissingValidationErrors('exceptions.groups.0.context.kind');

    $this->postJson(route('api.v1.exceptions.store'), [...exceptionsEnvelope([exceptionGroupPayload()]), 'type' => 'runtime'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type');

    config(['excubia.push_max_kilobytes' => 1]);
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['message' => str_repeat('x', 1000)]), exceptionGroupPayload(['message' => str_repeat('y', 1000), 'fingerprint' => str_repeat('c', 64)])]), $headers)
        ->assertStatus(413);

    expect(ExceptionGroup::query()->count())->toBe(0);
});

it('stores an exception group with a context kind this app does not know as unknown (#169)', function () {
    [$project, $token] = telemetryProject();

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['context' => ['kind' => 'futureKind', 'name' => 'x']])]), ['Authorization' => "Bearer {$token}"])
        ->assertCreated();

    expect($project->exceptionGroups()->sole()->context_kind)->toBe('unknown');
});

it('prunes runtime aggregates and exception groups past their retention', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    config(['excubia.runtime_retention_days' => 14, 'excubia.exceptions_retention_days' => 90]);

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([
        ['type' => 'request', 'bucket' => '2026-10-01T10:00:00Z', 'sampleRate' => 1, 'route' => 'old', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 1, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1],
        ['type' => 'request', 'bucket' => '2026-11-04T10:00:00Z', 'sampleRate' => 1, 'route' => 'new', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 1, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1],
    ]), $headers)->assertCreated();
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([
        exceptionGroupPayload(['firstSeen' => '2026-06-01T10:00:00Z', 'lastSeen' => '2026-07-01T10:00:00Z']),
        exceptionGroupPayload(['fingerprint' => str_repeat('d', 64)]),
    ]), $headers)->assertCreated();

    $this->artisan('excubia:prune-telemetry --dry-run')
        ->expectsOutputToContain('Would delete 1 runtime aggregates and 1 exception groups.')
        ->assertSuccessful();

    expect(RuntimeAggregate::query()->count())->toBe(2)
        ->and(ExceptionGroup::query()->count())->toBe(2);

    $this->artisan('excubia:prune-telemetry')->assertSuccessful();

    expect(RuntimeAggregate::query()->pluck('dimensions')->pluck('route')->all())->toBe(['new'])
        ->and(ExceptionGroup::query()->pluck('fingerprint')->all())->toBe([str_repeat('d', 64)]);
});

it('prunes with the Data retention settings over the config defaults', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    app(SettingsRepositoryService::class)->setMany(['runtime_retention_days' => 1, 'exceptions_retention_days' => 1]);

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([
        ['type' => 'request', 'bucket' => '2026-11-04T10:00:00Z', 'sampleRate' => 1, 'route' => 'yesterday', 'method' => 'GET', 'statusClass' => '2xx', 'count' => 1, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1],
    ]), $headers)->assertCreated();
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([
        exceptionGroupPayload(['firstSeen' => '2026-11-01T10:00:00Z', 'lastSeen' => '2026-11-02T10:00:00Z']),
    ]), $headers)->assertCreated();

    $this->artisan('excubia:prune-telemetry')->assertSuccessful();

    expect(RuntimeAggregate::query()->count())->toBe(0)
        ->and(ExceptionGroup::query()->count())->toBe(0);
});

it('keeps the first and last release of an exception group and flags a regression (#106)', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    $push = fn (array $group, ?string $release) => test()->postJson(
        route('api.v1.exceptions.store'),
        array_replace_recursive(exceptionsEnvelope([$group]), $release === null ? [] : ['exceptions' => ['release' => $release]]),
        $headers,
    )->assertCreated();
    $group = fn (): ExceptionGroup => $project->exceptionGroups()->sole();

    $push(exceptionGroupPayload(), 'v1.0.0');
    $push(exceptionGroupPayload(['lastSeen' => '2026-11-05T11:40:00Z']), 'v1.1.0');
    expect($group())->first_release->toBe('v1.0.0')->last_release->toBe('v1.1.0')->regressed_release->toBeNull();

    // Back in the release it was last seen in: the fix may not be deployed yet, only a reopen.
    $group()->update(['status' => 'resolved', 'resolved_at' => Date::now()]);
    $push(exceptionGroupPayload(['lastSeen' => '2026-11-05T11:45:00Z']), 'v1.1.0');
    expect($group())->status->toBe(ExceptionStatusEnum::Open)->regressed_release->toBeNull();

    // Back in a later release: a regression in that release.
    $group()->update(['status' => 'resolved', 'resolved_at' => Date::now()]);
    $push(exceptionGroupPayload(['lastSeen' => '2026-11-05T11:50:00Z']), 'v1.2.0');
    expect($group())->status->toBe(ExceptionStatusEnum::Open)->last_release->toBe('v1.2.0')->regressed_release->toBe('v1.2.0');

    // A batch without a release (older core) keeps what is known.
    $push(exceptionGroupPayload(['lastSeen' => '2026-11-05T11:55:00Z']), null);
    expect($group())->first_release->toBe('v1.0.0')->last_release->toBe('v1.2.0')->count->toBe(15);
});

it('stores exception groups without a release as before (#106)', function () {
    [$project, $token] = telemetryProject();

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload()]), ['Authorization' => "Bearer {$token}"])->assertCreated();
    $this->postJson(route('api.v1.exceptions.store'), [...exceptionsEnvelope([exceptionGroupPayload()]), 'exceptions' => ['groups' => [exceptionGroupPayload()], 'release' => str_repeat('a', 101)]], ['Authorization' => "Bearer {$token}"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('exceptions.release');

    expect($project->exceptionGroups()->sole())->first_release->toBeNull()->last_release->toBeNull()->regressed_release->toBeNull();
});

it('keeps the environment of a runtime batch on the project (core #203) and drops an invalid one', function () {
    [$project, $token] = telemetryProject();
    $push = fn (?string $environment) => test()->postJson(
        route('api.v1.runtime.store'),
        array_replace_recursive(runtimeEnvelope(), $environment === null ? [] : ['runtime' => ['environment' => $environment]]),
        ['Authorization' => "Bearer {$token}"],
    );

    $push('production')->assertCreated();
    expect($project->fresh()?->environment)->toBe('production');

    // Cores before 1.0.0-beta.4 send none: the last known value stays.
    $push(null)->assertCreated();
    expect($project->fresh()?->environment)->toBe('production');

    // Never a hostname: dropped, and the batch is still stored.
    $push('web-1.example.com')->assertCreated();
    expect($project->fresh()?->environment)->toBe('production')
        ->and($project->runtimeAggregates()->count())->toBe(6);

    $push('staging')->assertCreated();
    expect($project->fresh()?->environment)->toBe('staging');
});

it('refuses unbounded counters and never overflows a stored count', function () {
    [$project, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];

    // #473: a count near PHP_INT_MAX was accepted once and the next push overflowed (500).
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['count' => PHP_INT_MAX])]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['exceptions.groups.0.count']);
    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([
        ['type' => 'request', 'bucket' => '2026-11-05T11:58:00Z', 'sampleRate' => 1, 'route' => 'projects.show', 'method' => 'GET', 'statusClass' => '2xx', 'count' => PHP_INT_MAX, 'errorCount' => 0, 'totalMs' => 1, 'maxMs' => 1],
    ]), $headers)->assertUnprocessable();

    // Saturated rows (several minutes at the cap) still render the project's pages.
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload()]), $headers)->assertCreated();
    $project->exceptionGroups()->update(['count' => PHP_INT_MAX - 5]);
    ExceptionOccurrence::query()->update(['count' => ExceptionGroup::MAX_COUNT]);
    ExceptionOccurrence::query()->first()?->replicate()->fill(['bucket' => '2026-11-05T11:00:00Z'])->save();
    $this->seed(PermissionSeeder::class);
    $viewer = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($viewer)->get(route('projects.show', $project->slug))->assertOk();
    $this->actingAs($viewer)->get(route('projects.view', [$project->slug, 'exceptions']))->assertOk();

    // A count stored before the bound saturates on the next push instead of overflowing.
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([exceptionGroupPayload(['count' => StorePushedRuntimeRequest::MAX_COUNTER])]), $headers)->assertCreated();

    expect($project->exceptionGroups()->sole()->count)->toBe(ExceptionGroup::MAX_COUNT);
});

it('rejects invalid and out-of-window timestamps before storing telemetry', function (string $timestamp) {
    [, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    $runtime = runtimeEnvelope();
    $runtime['runtime']['aggregates'][0]['bucket'] = $timestamp;

    $this->postJson(route('api.v1.runtime.store'), $runtime, $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('runtime.aggregates.0.bucket');

    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([
        exceptionGroupPayload(['firstSeen' => $timestamp, 'lastSeen' => $timestamp]),
    ]), $headers)->assertUnprocessable()->assertJsonValidationErrors([
        'exceptions.groups.0.firstSeen',
        'exceptions.groups.0.lastSeen',
    ]);
    expect(RuntimeAggregate::query()->exists())->toBeFalse()
        ->and(ExceptionGroup::query()->exists())->toBeFalse();
})->with([
    'invalid leap day' => '2026-02-29T10:00:00Z',
    'invalid month' => '2026-13-05T10:00:00Z',
    'outside the clock allowance' => '2026-11-06T12:01:00Z',
]);

it('preserves distinct runtime minutes within the clock allowance and clamps exception timestamps', function () {
    [, $token] = telemetryProject();
    $headers = ['Authorization' => "Bearer {$token}"];
    $aggregate = runtimeEnvelope()['runtime']['aggregates'][0];

    $this->postJson(route('api.v1.runtime.store'), runtimeEnvelope([
        [...$aggregate, 'bucket' => '2026-11-05T12:04:00Z'],
        [...$aggregate, 'bucket' => '2026-11-05T12:05:00Z'],
    ]), $headers)->assertCreated();
    $this->postJson(route('api.v1.exceptions.store'), exceptionsEnvelope([
        exceptionGroupPayload(['firstSeen' => '2026-11-05T12:04:00Z', 'lastSeen' => '2026-11-05T12:05:00Z']),
    ]), $headers)->assertCreated();

    $group = ExceptionGroup::query()->sole();
    expect(RuntimeAggregate::query()->where('type', 'request')->orderBy('bucket')
        ->get()->map(fn (RuntimeAggregate $aggregate) => $aggregate->bucket->toIso8601ZuluString())->all())
        ->toBe(['2026-11-05T12:04:00Z', '2026-11-05T12:05:00Z'])
        ->and($group->first_seen_at->toIso8601ZuluString())->toBe('2026-11-05T12:00:00Z')
        ->and($group->last_seen_at->toIso8601ZuluString())->toBe('2026-11-05T12:00:00Z');
});
