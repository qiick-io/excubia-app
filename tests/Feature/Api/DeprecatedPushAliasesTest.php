<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Models\IngestRejection;
use App\Models\Project;

/**
 * The unversioned push paths stay as deprecated aliases of `/api/v1` until Excubia 2.0: the same
 * handlers, token and rate limit, plus `Deprecation` (RFC 9745) and links to the guide and the new path.
 */
function deprecatedAliasExample(string $resource): array
{
    $specification = json_decode((string) file_get_contents(resource_path('openapi/ingest-v1.json')), true, flags: JSON_THROW_ON_ERROR);

    return $specification['paths']['/api/v1/'.$resource]['post']['requestBody']['content']['application/json']['example'];
}

const DEPRECATED_ALIAS_DEPRECATION = '@1798329600';

const DEPRECATED_ALIAS_GUIDE = '<https://github.com/qiick-io/excubia-app/blob/develop/docs/API.md#deprecated-unversioned-paths>; rel="deprecation"';

it('stores a push on the deprecated alias and points at the v1 path', function (string $resource): void {
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());

    $response = $this->postJson('/api/'.$resource, deprecatedAliasExample($resource), ['Authorization' => 'Bearer '.$token])
        ->assertCreated()->assertJsonPath('status', 'stored')
        ->assertHeader('Deprecation', DEPRECATED_ALIAS_DEPRECATION)
        ->assertHeaderMissing('Sunset');

    expect($response->headers->all('link'))->toContain(DEPRECATED_ALIAS_GUIDE, '</api/v1/'.$resource.'>; rel="successor-version"');

    $this->postJson('/api/v1/'.$resource, deprecatedAliasExample($resource), ['Authorization' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('status', 'duplicate')
        ->assertHeaderMissing('Deprecation')->assertHeaderMissing('Link');
})->with(['reports', 'runtime', 'exceptions']);

it('marks rejected alias pushes as deprecated and counts them under the endpoint', function (): void {
    $response = $this->postJson('/api/runtime')->assertUnauthorized()->assertHeader('Deprecation', DEPRECATED_ALIAS_DEPRECATION);

    expect($response->headers->all('link'))->toContain('</api/v1/runtime>; rel="successor-version"');
    $this->postJson('/api/v1/runtime')->assertUnauthorized();
    expect(IngestRejection::query()->where('endpoint', 'runtime')->sum('count'))->toBe(2);
});

it('shares one rate limit between the alias and the v1 path', function (): void {
    config(['excubia.push_requests_per_minute' => 1]);
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());

    $this->postJson('/api/v1/reports', [], ['Authorization' => 'Bearer '.$token])->assertUnprocessable();
    $this->postJson('/api/reports', [], ['Authorization' => 'Bearer '.$token])->assertTooManyRequests()
        ->assertHeader('Deprecation', DEPRECATED_ALIAS_DEPRECATION);
});

it('serves the OpenAPI document on the deprecated alias too', function (): void {
    $response = $this->get('/api/openapi.json')->assertOk()->assertHeader('Deprecation', DEPRECATED_ALIAS_DEPRECATION);

    expect($response->headers->all('link'))->toContain('</api/v1/openapi.json>; rel="successor-version"');
});
