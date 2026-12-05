<?php

declare(strict_types=1);

it('warns about catch-all proxy trust in production without blocking deployment', function (string $proxies): void {
    app()->instance('env', 'production');
    config(['excubia.trusted_proxies' => $proxies]);

    $this->artisan('excubia:check-trusted-proxies')
        ->expectsOutputToContain('Catch-all TRUSTED_PROXIES')
        ->assertSuccessful();
})->with([
    '*',
    '**',
    '0.0.0.0/0',
    '10.0.0.0/0',
    '0.0.0.0/00',
    '0.0.0.0/1, 128.0.0.0/1',
    '::/0',
    '0::0/0',
    '::/1, 8000::/1',
    '192.168.1.1, ::/0',
]);

it('keeps the proxy check quiet for supported configurations', function (string $environment, ?string $proxies): void {
    app()->instance('env', $environment);
    config(['excubia.trusted_proxies' => $proxies]);

    $this->artisan('excubia:check-trusted-proxies')->doesntExpectOutput()->assertSuccessful();
})->with([
    'production with explicit proxies' => ['production', '192.168.1.1, 10.0.0.0/24, fd00::/64'],
    'production without an explicit proxy setting' => ['production', null],
    'private IPv4 ranges' => ['production', '10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16'],
    'shared IPv4 range' => ['production', '100.64.0.0/10'],
    'private IPv6 ranges' => ['production', 'fc00::/7, fd00::/8'],
    'single bridge gateway' => ['production', '172.18.0.1'],
    'local testing with wildcard proxies' => ['local', '*'],
]);
