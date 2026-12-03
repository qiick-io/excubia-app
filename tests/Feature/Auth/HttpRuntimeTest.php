<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

it('runs feature requests with web authorisation and restores console mode for fixtures', function () {
    Route::post('/testing/http-runtime', fn (): array => ['isRunningInConsole' => app()->runningInConsole()])
        ->middleware('web');

    expect(app()->runningInConsole())->toBeTrue();

    $this->postJson('/testing/http-runtime')->assertOk()->assertExactJson(['isRunningInConsole' => false]);
    $this->postJson('/testing/http-runtime', headers: ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(419);

    expect(app()->runningInConsole())->toBeTrue();
});
