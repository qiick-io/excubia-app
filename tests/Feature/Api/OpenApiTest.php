<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Models\Project;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

it('serves the OpenAPI 3.1 document for the registered ingest routes without authentication', function (): void {
    $response = $this->get('/api/openapi.json')->assertOk()->assertHeader('Content-Type', 'application/json');
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);

    $specification = json_decode($response->baseResponse->getFile()->getContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($specification['openapi'])->toBe('3.1.0');
    $token = app(RotateProjectTokenAction::class)->execute(Project::factory()->create());
    foreach (['reports', 'runtime', 'exceptions'] as $resource) {
        $path = '/api/'.$resource;
        $body = $specification['paths'][$path]['post']['requestBody']['content']['application/json']['example'];
        $this->postJson($path, $body, ['Authorization' => 'Bearer '.$token])->assertCreated();
    }
});
