<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Models\Project;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Idempotency\IdempotencyStoreException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** @return array<string, mixed> */
function ingestOpenApi(): array
{
    $response = test()->get('/api/v1/openapi.json')->assertOk()->assertHeader('Content-Type', 'application/json');
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);

    return json_decode($response->baseResponse->getFile()->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $specification */
function assertIngestOpenApiError(array $specification, string $path, int $status, TestResponse $response): void
{
    $name = basename($specification['paths'][$path]['post']['responses'][$status]['$ref']);
    $schema = $specification['components']['responses'][$name]['content']['application/json']['schema']['allOf'];
    $shape = $specification['components']['schemas'][basename($schema[0]['$ref'])];

    $response->assertStatus($status)->assertJsonStructure($shape['required']);
    expect($response->json('error'))->toBeIn($schema[1]['properties']['error']['enum'])
        ->and($response->json('message'))->toBeString()->not->toBeEmpty();
}

it('serves the OpenAPI 3.1 document and matches ingest examples, receipts and errors', function (string $resource): void {
    $specification = ingestOpenApi();
    expect($specification['openapi'])->toBe('3.1.0');
    $path = '/api/v1/'.$resource;
    $operation = $specification['paths'][$path]['post'];
    $body = $operation['requestBody']['content']['application/json']['example'];
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $authenticated = ['Authorization' => 'Bearer '.$token];
    $headers = [...$authenticated, 'Idempotency-Key' => (string) Str::uuid()];

    $created = $this->postJson($path, $body, $headers)->assertCreated()->assertJsonPath('status', 'stored')
        ->assertHeaderMissing('Idempotent-Replayed');
    $replayed = $this->postJson($path, $body, $headers)->assertCreated()->assertExactJson($created->json());
    $replayed->assertHeader('Idempotent-Replayed', $operation['responses'][201]['headers']['Idempotent-Replayed']['schema']['const']);
    $duplicate = $this->postJson($path, $body, $authenticated)->assertOk()->assertJsonPath('status', 'duplicate');

    foreach ([201 => $created, 200 => $duplicate] as $status => $response) {
        $receipt = basename($operation['responses'][$status]['content']['application/json']['schema']['$ref']);
        $schema = $specification['components']['schemas'][$receipt];
        $response->assertJsonStructure($schema['required']);
        expect($response->json('status'))->toBeIn($schema['properties']['status']['enum']);

        if ($resource === 'reports') {
            expect($schema['properties']['reportId'])->toBe(['type' => 'string', 'format' => 'uuid'])
                ->and(Str::isUuid($response->json('reportId')))->toBeTrue();
            $response->assertJsonPath('reportId', $created->json('reportId'));
        } else {
            $response->assertJsonPath('capabilities.privacyLevel', 'aggregate')
                ->assertJsonStructure(['capabilities' => $specification['components']['schemas']['Capabilities']['required']]);
        }
    }

    assertIngestOpenApiError($specification, $path, 401, $this->postJson($path, $body));
    assertIngestOpenApiError($specification, $path, 405, $this->getJson($path)->assertHeader('Allow', 'POST'));
    assertIngestOpenApiError($specification, $path, 400, $this->postJson($path, $body, [...$headers, 'Idempotency-Key' => 'invalid']));
    assertIngestOpenApiError($specification, $path, 422, $this->postJson($path, [...$body, 'sentAt' => '2026-11-07T08:01:00Z'], $headers));
    $invalid = $this->postJson($path, [...$body, 'protocolVersion' => 2], $authenticated)->assertJsonValidationErrors('protocolVersion');
    assertIngestOpenApiError($specification, $path, 422, $invalid);

    $server = ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token];
    $payload = json_encode($body, JSON_THROW_ON_ERROR);
    assertIngestOpenApiError($specification, $path, 422, $this->call('POST', $path, [], [], [], $server, $payload));
    assertIngestOpenApiError($specification, $path, 415, $this->call('POST', $path, [], [], [], [
        ...$server, 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid(),
    ], $payload));
})->with(['reports', 'runtime', 'exceptions']);

it('documents retryable store outages on keyed ingests', function (): void {
    $specification = ingestOpenApi();
    $path = '/api/v1/reports';
    $body = $specification['paths'][$path]['post']['requestBody']['content']['application/json']['example'];
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    $this->mock(IdempotencyStoreContract::class)->shouldReceive('claim')->once()->andThrow(IdempotencyStoreException::class);

    $response = $this->postJson($path, $body, ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()]);
    $response->assertHeader('Retry-After', (string) config('http-basics.idempotency.stale_after_seconds'));
    assertIngestOpenApiError($specification, $path, 503, $response);
});
