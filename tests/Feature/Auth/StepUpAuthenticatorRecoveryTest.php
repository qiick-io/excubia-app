<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Enums\StepUpMethodEnum;

require_once __DIR__.'/../../Support/StepUpFactorLockout.php';

it('clears only password confirmation after a verified local password sign-in', function (): void {
    $user = User::factory()->create();
    $failures = seedLockedStepUpFactors($user, StepUpMethodEnum::Password, StepUpMethodEnum::Totp);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'incorrect'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
    expect($failures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($failures())->toBe([null, LOCKED_AUTHENTICATOR_FAILURES]);
});

it('clears the password counter at two-factor completion only with verified password provenance', function (bool $hasVerifiedPassword): void {
    $user = User::factory()->withTwoFactor()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt((new Google2FA)->generateSecretKey()),
    ]);
    $failures = seedLockedStepUpFactors($user, StepUpMethodEnum::Password, StepUpMethodEnum::Totp);

    if ($hasVerifiedPassword) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
    } else {
        $this->withSession(['login.id' => $user->id]);
    }

    $this->postJson(route('two-factor.login.store'), ['code' => 'invalid'])->assertUnprocessable();
    $this->assertGuest();
    expect($failures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);

    $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->post(route('two-factor.login.store'), ['code' => $code])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($failures())->toBe([$hasVerifiedPassword ? null : LOCKED_AUTHENTICATOR_FAILURES, null]);
})->with(['password challenge' => true, 'challenge without verified password' => false]);

it('clears the TOTP lockout only after verified enrollment commits', function (): void {
    $user = User::factory()->create();
    $failures = seedLockedStepUpFactors($user, StepUpMethodEnum::Password, StepUpMethodEnum::Totp);
    app(EnableTwoFactorAuthentication::class)($user);
    $confirm = app(ConfirmTwoFactorAuthentication::class);
    $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
    $code = (new Google2FA)->getCurrentOtp($secret);

    expect(fn () => $confirm($user, 'invalid'))->toThrow(ValidationException::class);
    expect($failures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);

    DB::transaction(function () use ($confirm, $user, $code, $failures): void {
        $confirm($user, $code);
        expect($failures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);
    });

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($failures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, null]);
});
