<?php

declare(strict_types=1);

it('warns about catch-all proxy trust in production without blocking deployment', function (string $proxies): void {
    app()->instance('env', 'production');
    config(['excubia.trusted_proxies' => $proxies]);

    $this->artisan('excubia:check-trusted-proxies')
        ->expectsOutputToContain('Catch-all TRUSTED_PROXIES')
        ->assertSuccessful();
})->with(['*', '**', '0.0.0.0/0', '::/0', '192.168.1.1, ::/0']);

it('keeps the proxy check quiet for supported configurations', function (string $environment, ?string $proxies): void {
    app()->instance('env', $environment);
    config(['excubia.trusted_proxies' => $proxies]);

    $this->artisan('excubia:check-trusted-proxies')->doesntExpectOutput()->assertSuccessful();
})->with([
    'production with explicit proxies' => ['production', '192.168.1.1, 10.0.0.0/24, fd00::/64'],
    'production without an explicit proxy setting' => ['production', null],
    'local testing with wildcard proxies' => ['local', '*'],
]);
