<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

it('rejects Excubia terms when changing a local password', function (string $password) {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->putJson(route('user-password.update'), [
        'current_password' => 'password',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('password')
        ->assertJsonPath('errors.password.0', __('validation.password.context_specific'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
})->with([
    'a role name' => ['rEaDeR23moonstone'],
    'a translated role name' => ['LeTtore202600river'],
    'a product name variant' => ['ExcuBia_APP2026'],
    'a symbol and year' => ['Excubia2026!harbour'],
    'a symbol before the year' => ['Admin@2026harbour'],
    'a leading symbol' => ['!Admin123harbourside'],
    'an inserted digit' => ['Exc3ubiaharbourside'],
    'letter substitutions' => ['3XcuB14!2026moon'],
    'mixed leetspeak' => ['5Uper@dm1n42!sun'],
]);

it('uses the current app name and operator-configured deployment terms', function () {
    config(['excubia.password_denylist' => 'Example Organisation, , IT, partner-status']);
    $settings = app(SettingsRepositoryService::class);
    $settings->save(['app_name' => 'München Map']);

    $isPasswordAllowed = fn (string $password): bool => Validator::make(
        ['password' => $password],
        ['password' => ['required', Password::defaults()]],
    )->passes();

    expect($isPasswordAllowed('MÜNCHEN-Map2026'))->toBeFalse()
        ->and($isPasswordAllowed('example_organisation2026'))->toBeFalse()
        ->and($isPasswordAllowed('PartnerStatus2026'))->toBeFalse()
        ->and($isPasswordAllowed('2026partnerstatusmoonstone'))->toBeFalse()
        ->and($isPasswordAllowed('circuitmoonstone'))->toBeTrue();

    $settings->save(['app_name' => 'Office Watch']);
    config(['excubia.password_denylist' => 'customer-status']);

    expect($isPasswordAllowed('MÜNCHEN-Map2026'))->toBeTrue()
        ->and($isPasswordAllowed('office_watch2026'))->toBeFalse()
        ->and($isPasswordAllowed('PartnerStatus2026'))->toBeTrue()
        ->and($isPasswordAllowed('CustomerStatus2026'))->toBeFalse();
});

it('rejects context words during a password reset with a valid token', function () {
    $user = User::factory()->create();
    $this->postJson(route('password.update'), [
        'token' => PasswordBroker::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'Excubia2026!harbour',
        'password_confirmation' => 'Excubia2026!harbour',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('validation.password.context_specific'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});
