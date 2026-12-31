<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;

afterEach(fn () => TrustProxies::flushState());

function bootWithTrustedProxies(?string $trustedProxies): void
{
    config(['excubia.trusted_proxies' => $trustedProxies]);
    (fn () => $this->configureTrustedProxies())->call(new AppServiceProvider(app()));
}

it('stops the boot on a catch-all trusted proxy entry and names it', function (string $trustedProxies, string $entry): void {
    expect(fn () => bootWithTrustedProxies($trustedProxies))
        ->toThrow(RuntimeException::class, "Remove the catch-all entry \"{$entry}\"");
})->with([
    ['*', '*'],
    [' * ', '*'],
    ['**', '**'],
    ['10.0.0.1, *', '*'],
    ['0.0.0.0/0', '0.0.0.0/0'],
    ['::/0', '::/0'],
    ['192.168.1.1, ::/0', '::/0'],
]);

it('honours listed proxy addresses and CIDRs', function (string $trustedProxies): void {
    bootWithTrustedProxies($trustedProxies);

    // The test client connects from 127.0.0.1.
    $this->get('/up', ['X-Forwarded-Proto' => 'https']);

    expect(request()->isSecure())->toBeTrue();
})->with(['127.0.0.1', ' 127.0.0.1 ', '10.0.0.1, 127.0.0.0/8']);

it('trusts nothing when the setting is empty', function (?string $trustedProxies): void {
    bootWithTrustedProxies($trustedProxies);

    $this->get('/up', ['X-Forwarded-Proto' => 'https']);

    expect(request()->isSecure())->toBeFalse();
})->with([null, '', ' , ']);
