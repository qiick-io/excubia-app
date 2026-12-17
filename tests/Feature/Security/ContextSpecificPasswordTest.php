<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

// The matching itself is tested in qiick/laravel-access; these cover Excubia's wiring.

beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
});

it('rejects Excubia\'s product words when changing a local password', function (string $password) {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->putJson(route('user-password.update'), [
        'current_password' => 'password',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('access::passwords.context_specific'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
})->with([
    'the product name' => ['ExcuBia_2026_2027!'],
    'the vendor name' => ['QIICK-2026-2027-!!'],
    'letter substitutions' => ['3XcuB14!2026!2027'],
]);

it('accepts a passphrase that only contains a product word', function () {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->putJson(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'Excubia2026!harbour',
        'password_confirmation' => 'Excubia2026!harbour',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('Excubia2026!harbour', $user->refresh()->password))->toBeTrue();
});

it('uses the current Application Name', function () {
    $settings = app(SettingsRepositoryService::class);
    $settings->save(['app_name' => 'München Map']);

    $isPasswordAllowed = fn (string $password): bool => Validator::make(
        ['password' => $password],
        ['password' => ['required', Password::defaults()]],
    )->passes();

    expect($isPasswordAllowed('MÜNCHEN-Map-2026!'))->toBeFalse()
        ->and($isPasswordAllowed('office_watch_2026'))->toBeTrue();

    $settings->save(['app_name' => 'Office Watch']);

    expect($isPasswordAllowed('MÜNCHEN-Map-2026!'))->toBeTrue()
        ->and($isPasswordAllowed('office_watch_2026'))->toBeFalse();
});

it('rejects the reset account\'s own words during a password reset with a valid token', function () {
    // The name is not in the request, so only the account the broker resolved supplies it.
    $user = User::factory()->create(['first_name' => 'Harbourmaster', 'last_name' => 'Quay']);

    $this->postJson(route('password.update'), [
        'token' => PasswordBroker::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'Harbourmaster-2026!',
        'password_confirmation' => 'Harbourmaster-2026!',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('access::passwords.context_specific'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});
