<?php

declare(strict_types=1);

use Inertia\DevTools\DevTools;
use Inertia\DevTools\DevToolsServiceProvider;

it('keeps request diagnostics off by default in the local environment', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    (new DevToolsServiceProvider(app()))->boot();

    expect(DevTools::enabled())->toBeFalse();
    $this->getJson('/_inertia/devtools/entries')->assertNotFound();
});

it('preserves Inertia diagnostics redaction defaults', function (): void {
    expect(config('inertia.devtools.redact.keys'))->toContain('password', 'token')
        ->and(config('inertia.devtools.redact.headers'))->toContain('authorization', 'cookie');
});
