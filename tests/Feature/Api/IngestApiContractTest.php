<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum;
use Qiick\HttpBasics\Idempotency\Fingerprinter;
use Qiick\HttpBasics\Idempotency\IdempotencyContextData;
use Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum;
use Qiick\HttpBasics\Idempotency\IdempotencyScopeData;
use Qiick\HttpBasics\Locale\LocaleNegotiator;

/**
 * Frozen ingest API (#50, `docs/API.md`): the status code and the JSON body of every documented
 * answer of `POST /api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions` must match
 * `tests/Fixtures/ingest-api-contract.json`. A failure here is a change to a public contract that
 * excubia-core 1.x relies on: within 1.x only additive changes are allowed, and they must be
 * announced in `docs/API.md` and the CHANGELOG before the snapshot is updated.
 *
 * Values that change per request (`reportId`) are replaced by their JSON type in angle brackets.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    // Production answers: with APP_DEBUG on, framework errors (405, 429) add exception and trace keys.
    config(['app.debug' => false, 'excubia.push_max_kilobytes' => 2, 'excubia.push_requests_per_minute' => 30]);
});

/**
 * @return array<string, mixed>
 */
function ingestContractSnapshot(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/ingest-api-contract.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The smallest valid envelope of each endpoint, with a fixed batch id.
 *
 * @return array<string, mixed>
 */
function ingestContractEnvelope(string $endpoint, string $batchId = '6f1c2b8e-4d3a-4f5b-9c7d-1e2f3a4b5c6d'): array
{
    $envelope = ['protocolVersion' => 1, 'batchId' => $batchId, 'sentAt' => '2026-11-07T08:00:00Z'];

    return $envelope + match ($endpoint) {
        'reports' => ['report' => ['schemaVersion' => 1, 'checks' => [], 'upgradePlan' => []]],
        'runtime' => ['type' => 'runtime', 'runtime' => ['bucketSeconds' => 60, 'aggregates' => []]],
        'exceptions' => ['type' => 'exceptions', 'exceptions' => ['groups' => []]],
    };
}

/**
 * Sends a raw body, so invalid JSON can be sent too.
 */
function ingestContractPost(string $endpoint, ?string $token, string $body, string $contentType = 'application/json'): TestResponse
{
    $server = ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'];

    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }

    return test()->call('POST', '/api/v1/'.$endpoint, [], [], [], $server, $body);
}

/**
 * The status, the contract headers and the body, with per-request values replaced by their type.
 *
 * @return array{status: int, body: mixed, headers?: list<string>}
 */
function ingestContractAnswer(TestResponse $response): array
{
    $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

    if (is_array($body) && array_key_exists('reportId', $body)) {
        expect($body['reportId'])->toBeString()->toBeUuid();
        $body['reportId'] = '<uuid>';
    }

    $answer = ['status' => $response->getStatusCode(), 'body' => $body];
    $headers = array_values(array_filter(['Retry-After'], fn (string $header): bool => $response->headers->has($header)));

    return $headers === [] ? $answer : $answer + ['headers' => $headers];
}

/**
 * Runs every documented case of one endpoint and returns its answers by case name.
 *
 * @return array<string, array<string, mixed>>
 */
function ingestContractAnswers(string $endpoint): array
{
    $project = Project::factory()->create();
    $token = app(RotateProjectTokenAction::class)->execute($project);
    $disabled = Project::factory()->create(['is_enabled' => false]);
    $disabledToken = app(RotateProjectTokenAction::class)->execute($disabled);
    $envelope = ingestContractEnvelope($endpoint);
    $json = json_encode($envelope, JSON_THROW_ON_ERROR);
    $answers = [];

    $answers['stored'] = ingestContractAnswer(ingestContractPost($endpoint, $token, $json));
    $answers['duplicate'] = ingestContractAnswer(ingestContractPost($endpoint, $token, $json));
    $answers['missing_token'] = ingestContractAnswer(ingestContractPost($endpoint, null, $json));
    $answers['unknown_token'] = ingestContractAnswer(ingestContractPost($endpoint, 'not-a-token', $json));
    $answers['disabled_project'] = ingestContractAnswer(ingestContractPost($endpoint, $disabledToken, $json));
    $answers['too_large'] = ingestContractAnswer(ingestContractPost($endpoint, $token, json_encode($envelope + ['padding' => str_repeat('a', 2100)], JSON_THROW_ON_ERROR)));
    $answers['protocol_version_2'] = ingestContractAnswer(ingestContractPost($endpoint, $token, json_encode(['protocolVersion' => 2] + ingestContractEnvelope($endpoint, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'), JSON_THROW_ON_ERROR)));
    $answers['invalid_json'] = ingestContractAnswer(ingestContractPost($endpoint, $token, '{"protocolVersion": 1,'));
    $answers['json_too_deep'] = ingestContractAnswer(ingestContractPost($endpoint, $token, str_repeat('[', 600).str_repeat(']', 600)));

    if ($endpoint === 'runtime') {
        $unknownType = ingestContractEnvelope($endpoint, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $unknownType['runtime']['aggregates'] = [['type' => 'typeFromANewerCore', 'bucket' => '2026-11-07T07:59:00Z', 'count' => 1]];
        $answers['unknown_runtime_type'] = ingestContractAnswer(ingestContractPost($endpoint, $token, json_encode($unknownType, JSON_THROW_ON_ERROR)));
    }

    $answers['wrong_method'] = ingestContractAnswer(test()->getJson('/api/v1/'.$endpoint, ['Authorization' => 'Bearer '.$token]));

    config(['excubia.push_requests_per_minute' => 1]);
    ingestContractPost($endpoint, 'throttle-'.$endpoint, $json);
    $answers['throttled'] = ingestContractAnswer(ingestContractPost($endpoint, 'throttle-'.$endpoint, $json));

    return $answers;
}

it('answers every documented case of the endpoint as frozen in the snapshot', function (string $endpoint) {
    expect(ingestContractAnswers($endpoint))->toBe(ingestContractSnapshot()['endpoints'][$endpoint]);
})->with(['reports', 'runtime', 'exceptions']);

it('answers oversized exception batches with the status the collector can split and retry', function (): void {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope('exceptions');
    $envelope['exceptions']['groups'] = array_fill(0, 101, []);

    ingestContractPost('exceptions', $token, json_encode($envelope, JSON_THROW_ON_ERROR))
        ->assertStatus(413);
});

it('validates oversized report lists at the list boundary', function (string $list, int $count): void {
    config(['excubia.push_max_kilobytes' => 32]);
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope('reports');
    $envelope['report'][$list] = array_fill(0, $count, []);

    ingestContractPost('reports', $token, json_encode($envelope, JSON_THROW_ON_ERROR))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['report.'.$list])
        ->assertJsonCount(1, 'errors');
})->with([['checks', 101], ['upgradePlan', 1001]]);

it('counts report findings across checks before validating individual findings', function (): void {
    config(['excubia.push_max_kilobytes' => 32]);
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope('reports');
    $envelope['report']['checks'] = [
        ['findings' => array_fill(0, 1000, [])],
        ['findings' => array_fill(0, 1001, [])],
    ];

    ingestContractPost('reports', $token, json_encode($envelope, JSON_THROW_ON_ERROR))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['report.checks'])
        ->assertJsonCount(1, 'errors');
});

it('charges the authenticated body budget by size across endpoints', function (): void {
    config(['excubia.push_max_kilobytes' => 512, 'excubia.push_requests_per_minute' => 3]);
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $secondToken = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $padding = ['padding' => str_repeat('a', 400 * 1024)];
    $report = json_encode(ingestContractEnvelope('reports') + $padding, JSON_THROW_ON_ERROR);
    $invalidRuntime = json_encode(['protocolVersion' => 2] + ingestContractEnvelope('runtime') + $padding, JSON_THROW_ON_ERROR);

    ingestContractPost('runtime', $token, $invalidRuntime)->assertUnprocessable();
    ingestContractPost('reports', $token, $report)->assertTooManyRequests()->assertHeader('Retry-After')
        ->assertJsonPath('error', 'too_many_requests');
    ingestContractPost('reports', $secondToken, $report)->assertCreated();

    $this->travel(61)->seconds();
    ingestContractPost('reports', $token, $report)->assertCreated();
});

it('replays a keyed ingest only for the same body and credential', function (string $endpoint) {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $otherToken = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $key = (string) Str::uuid();
    $envelope = ingestContractEnvelope($endpoint);
    $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $key];

    $first = $this->postJson('/api/v1/'.$endpoint, $envelope, $headers)->assertCreated();
    $this->postJson('/api/v1/'.$endpoint, $envelope, $headers)
        ->assertCreated()->assertExactJson($first->json())->assertHeader('Idempotent-Replayed', 'true');
    $this->postJson('/api/v1/'.$endpoint, [...$envelope, 'sentAt' => '2026-11-07T08:01:00Z'], $headers)
        ->assertUnprocessable()->assertJsonPath('error', 'idempotency_payload_mismatch');
    $this->postJson('/api/v1/'.$endpoint, $envelope, ['Authorization' => 'Bearer '.$otherToken, 'Idempotency-Key' => $key])
        ->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
})->with(['reports', 'runtime', 'exceptions']);

it('returns a retryable conflict while a matching push is in flight', function () {
    $project = Project::factory()->create();
    $token = app(RotateProjectTokenAction::class)->execute($project);
    $envelope = ingestContractEnvelope('reports');
    $key = (string) Str::uuid();
    $request = Request::create('/api/v1/reports', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($envelope, JSON_THROW_ON_ERROR));
    $request->attributes->set('project', $project);
    $bucket = app(CredentialBucketResolverContract::class)->bucket($request);
    expect($bucket)->toBeString()->not->toContain($project->push_token_hash);
    $fingerprint = app(Fingerprinter::class)->fingerprint($request, 2048, app(LocaleNegotiator::class)->current($request)->locale, $bucket);
    $claim = app(IdempotencyStoreContract::class)->claim(
        new IdempotencyScopeData($bucket, 'POST', '/api/v1/reports'),
        $key,
        $fingerprint,
        new DateTimeImmutable,
        new IdempotencyContextData(IdempotencyKeyFormatEnum::Uuid),
    );
    expect($claim->outcome)->toBe(ClaimOutcomeEnum::New);

    $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $key];
    $this->postJson('/api/v1/reports', $envelope, $headers)
        ->assertConflict()->assertJsonPath('error', 'idempotency_in_progress')
        ->assertHeader('Retry-After', (string) config('http-basics.idempotency.lock_ttl_seconds'));
    expect($project->healthReports()->exists())->toBeFalse();

    $this->postJson('/api/v1/runtime', ingestContractEnvelope('runtime'), $headers)->assertCreated();
});

it('applies the operator body limit equally to keyed and unkeyed pushes', function () {
    $limit = (int) env('EXCUBIA_PUSH_MAX_KILOBYTES', 1024);
    config(['excubia.push_max_kilobytes' => $limit]);
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope('reports');
    $headers = ['Authorization' => 'Bearer '.$token];
    $keyedHeaders = [...$headers, 'Idempotency-Key' => (string) Str::uuid()];
    $padding = $limit * 1024 - strlen(json_encode([...$envelope, 'padding' => ''], JSON_THROW_ON_ERROR));
    $envelope['padding'] = str_repeat('x', $padding + 1);
    $this->postJson('/api/v1/reports', $envelope, $keyedHeaders)->assertStatus(413);
    $this->postJson('/api/v1/reports', $envelope, $headers)->assertStatus(413);

    $envelope['padding'] = substr($envelope['padding'], 1);
    $this->postJson('/api/v1/reports', $envelope, $keyedHeaders)->assertCreated();
    $this->postJson('/api/v1/reports', $envelope, $headers)->assertOk()->assertJsonPath('status', 'duplicate');
});

it('requires the ingest batch id in the JSON body', function (string $endpoint) {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope($endpoint);
    $query = http_build_query(['batchId' => $envelope['batchId']]);
    unset($envelope['batchId']);

    ingestContractPost($endpoint.'?'.$query, $token, json_encode($envelope, JSON_THROW_ON_ERROR))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('batchId');
})->with(['reports', 'runtime', 'exceptions']);

it('rejects form fields and JSON bytes sent as plain text', function (string $endpoint) {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $envelope = ingestContractEnvelope($endpoint);

    $this->post('/api/v1/'.$endpoint, $envelope, [
        'Accept' => 'application/json',
        'Authorization' => 'Bearer '.$token,
        'Content-Type' => 'application/x-www-form-urlencoded',
    ])->assertUnprocessable()->assertJsonValidationErrors(['batchId', 'sentAt']);

    ingestContractPost($endpoint, $token, json_encode($envelope, JSON_THROW_ON_ERROR), 'text/plain')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['batchId', 'sentAt']);
})->with(['reports', 'runtime', 'exceptions']);

it('stores the validated JSON values when the query contains conflicting fields', function (string $endpoint) {
    $project = Project::factory()->create();
    $token = app(RotateProjectTokenAction::class)->execute($project);
    $envelope = ingestContractEnvelope($endpoint);
    $body = json_encode($envelope, JSON_THROW_ON_ERROR);
    $queryBatchId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $query = http_build_query(['batchId' => $queryBatchId, 'sentAt' => '2026-11-06T08:00:00Z', 'protocolVersion' => 2]);

    ingestContractPost($endpoint.'?'.$query, $token, $body)->assertCreated();

    if ($endpoint === 'reports') {
        $report = $project->healthReports()->sole();

        expect($report->batch_id)->toBe($envelope['batchId'])
            ->and($report->generated_at->equalTo(Date::parse($envelope['sentAt'])))->toBeTrue();
    }

    ingestContractPost($endpoint, $token, $body)->assertOk()->assertJsonPath('status', 'duplicate');
    ingestContractPost($endpoint, $token, json_encode(ingestContractEnvelope($endpoint, $queryBatchId), JSON_THROW_ON_ERROR))
        ->assertCreated();
})->with(['reports', 'runtime', 'exceptions']);

it('uses the same decoded JSON member for validation and batch idempotency', function (string $endpoint) {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $earlierBatchId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $envelope = json_encode(ingestContractEnvelope($endpoint), JSON_THROW_ON_ERROR);
    $repeatedMemberBody = '{"batchId":"'.$earlierBatchId.'",'.substr($envelope, 1);

    ingestContractPost($endpoint, $token, $repeatedMemberBody)->assertCreated();
    ingestContractPost($endpoint, $token, $envelope)->assertOk()->assertJsonPath('status', 'duplicate');
    ingestContractPost($endpoint, $token, json_encode(ingestContractEnvelope($endpoint, $earlierBatchId), JSON_THROW_ON_ERROR))
        ->assertCreated();
})->with(['reports', 'runtime', 'exceptions']);

it('freezes exactly the routes of routes/api.php, each documented in docs/API.md', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/'))
        ->map(fn ($route): string => implode('|', $route->methods()).' /'.$route->uri())
        ->sort()
        ->values()
        ->all();
    $documentation = (string) file_get_contents(base_path('docs/API.md'));

    expect($routes)->toBe([
        'GET|HEAD /api/openapi.json', 'GET|HEAD /api/v1/openapi.json',
        'POST /api/exceptions', 'POST /api/reports', 'POST /api/runtime',
        'POST /api/v1/exceptions', 'POST /api/v1/reports', 'POST /api/v1/runtime',
    ])
        ->and(array_keys(ingestContractSnapshot()['endpoints']))->toBe(['reports', 'runtime', 'exceptions']);

    expect($documentation)->toContain('`GET /api/v1/openapi.json`');

    foreach (['reports', 'runtime', 'exceptions'] as $endpoint) {
        expect($documentation)->toContain('`POST /api/'.$endpoint.'`');
    }
});
