<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
});

it('accepts a password of one character type', function (string $password) {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => $password,
        'password_confirmation' => $password,
    ])->assertSessionHasNoErrors()->assertRedirect(route('security.edit'));

    expect(Hash::check($password, $user->refresh()->password))->toBeTrue()
        ->and(Password::defaults()->toPasswordRulesString())->not->toContain('required:');
    Http::assertNothingSent();
})->with([
    'lowercase letters' => ['chestnutmoonflowers'],
    'uppercase letters' => ['SILVEROAKRIVERBANK'],
    'digits' => ['5729481360475832'],
    'symbols' => ['~^-^_...&+*{!}??'],
]);

it('enforces 15 to 128 characters, counted in characters', function () {
    $isValid = fn (string $password): bool => Validator::make(['password' => $password], ['password' => Password::default()])->passes();

    expect($isValid(str_repeat('q', 14)))->toBeFalse()
        ->and($isValid(str_repeat('q', 15)))->toBeTrue()
        ->and($isValid(str_repeat('é', 15)))->toBeTrue()
        ->and($isValid(str_repeat('q', 128)))->toBeTrue()
        ->and($isValid(str_repeat('q', 129)))->toBeFalse();
});

it('falls back to the strong policy for a saved weak or medium one', function (string $policy) {
    // NIST SP 800-63B-4: Excubia's password sign-in does not always challenge a second factor.
    app(SettingsRepositoryService::class)->save(['password_policy' => $policy]);

    expect(Validator::make(['password' => str_repeat('q', 12)], ['password' => Password::default()])->fails())->toBeTrue();
})->with(['weak', 'medium']);

it('refuses a password that is shaped like a hash', function () {
    expect(Validator::make(['password' => Hash::make('a long enough passphrase')], ['password' => Password::default()])->fails())->toBeTrue();
});

it('shares the package guidance and its minimum for new-password fields', function () {
    $this->get(route('password.reset', ['token' => 'any-token']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('passwordGuidance', __('access::passwords.guidance', ['min' => 15, 'max' => 128]))
            ->where('passwordMinLength', 15));
});
