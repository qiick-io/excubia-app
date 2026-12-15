<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class);

/**
 * OUTBOUND_ALLOW_PRIVATE_HOSTS is the ceiling of every outbound SSRF check: an off value or a typo
 * a deployment template renders must keep private hosts refused, as only an explicit true opens them.
 *
 * OIDC private hosts are a published literal (`oidc.http.allow_private_hosts`); the package refuses
 * the boot when OIDC_ALLOW_PRIVATE_HOSTS is present, so this file never reads that env key.
 */
it('reads the outbound private-host opt-in as a strict boolean', function (string $value, bool $isAllowed): void {
    putenv("OUTBOUND_ALLOW_PRIVATE_HOSTS={$value}");

    try {
        expect((require config_path('outbound.php'))['ssrf']['allow_private_hosts'])->toBe($isAllowed);
    } finally {
        putenv('OUTBOUND_ALLOW_PRIVATE_HOSTS');
    }
})->with([
    'off' => ['off', false],
    'no' => ['no', false],
    'typo' => ['ture', false],
    'false' => ['false', false],
    'zero' => ['0', false],
    'true' => ['true', true],
    'one' => ['1', true],
    'yes' => ['yes', true],
]);

it('keeps oidc private hosts as a published literal, not an env read', function (): void {
    putenv('OIDC_ALLOW_PRIVATE_HOSTS=true');

    try {
        $config = require config_path('oidc.php');
    } finally {
        putenv('OIDC_ALLOW_PRIVATE_HOSTS');
    }

    expect($config['http']['allow_private_hosts'])->toBeFalse()
        ->and(file_get_contents(config_path('oidc.php')))->not->toContain("env('OIDC_ALLOW_PRIVATE_HOSTS'");
});
