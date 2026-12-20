<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('keeps the saved recovery codes of a passkey holder when Security is read', function () {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $codes = $user->fresh()->recoveryCodes();
    Event::fake([TwoFactorAuthenticationDisabled::class]);
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');

    $this->get(route('security.edit'))->assertOk();
    $this->travel(2)->seconds();
    $this->get(route('security.edit'))->assertOk();

    Event::assertNotDispatched(TwoFactorAuthenticationDisabled::class);
    expect($user->fresh()->recoveryCodes())->toBe($codes);
});

it('clears only an abandoned, unconfirmed authenticator secret when Security is opened again', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    $security = route('security.edit');

    // The first read with a pending secret keeps it, also in a browser that never opened Security.
    app(EnableTwoFactorAuthentication::class)($user);
    Event::fake([TwoFactorAuthenticationDisabled::class]);
    identityProof($this, 'recent');
    $this->get($security)->assertOk();
    expect($user->fresh()->two_factor_secret)->not->toBeNull();

    // A later visit finds the enrollment unfinished.
    identityProof($this, 'recent');
    $this->travel(2)->seconds();
    $this->get($security)->assertOk();
    expect($user->fresh()->two_factor_secret)->toBeNull()->and($user->fresh()->two_factor_recovery_codes)->toBeNull();
    Event::assertNotDispatched(TwoFactorAuthenticationDisabled::class);
});

it('keeps an enrollment that was confirmed while a Security read was clearing it', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    app(EnableTwoFactorAuthentication::class)($user);
    identityProof($this, 'recent');
    $this->get(route('security.edit'))->assertOk();

    // Another request confirms the enrollment: this browser's request still holds the pending account.
    DB::table('users')->where('id', $user->id)->update(['two_factor_confirmed_at' => now()]);
    $code = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->two_factor_secret));
    identityProof($this, 'recent', 'totp', ['code' => $code]);
    $this->travel(2)->seconds();
    $this->get(route('security.edit'))->assertOk();

    expect($user->fresh()->two_factor_secret)->not->toBeNull()->and($user->fresh()->two_factor_recovery_codes)->not->toBeNull();
});

it('refuses to confirm an enrollment a Security read has cleared', function () {
    $user = User::factory()->create();
    app(EnableTwoFactorAuthentication::class)($user);
    $code = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->two_factor_secret));

    // The cleanup wins the row: the confirming request still holds the pending secret.
    DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null]);

    expect(fn () => app(ConfirmTwoFactorAuthentication::class)($user, $code))->toThrow(ValidationException::class)
        ->and($user->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('keeps the recovery codes when a first passkey is registered while a Security read clears the enrollment', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    app(EnableTwoFactorAuthentication::class)($user);
    $codes = $user->fresh()->two_factor_recovery_codes;
    identityProof($this, 'recent');
    $this->get(route('security.edit'))->assertOk();
    identityProof($this, 'recent');
    $this->travel(2)->seconds();

    // The registration commits after the read looked for passkeys (once a separate query) and before
    // its write: it kept the existing codes, so the write must not clear them.
    $isRegistered = false;
    DB::listen(function (QueryExecuted $query) use ($user, &$isRegistered): void {
        if (! $isRegistered && preg_match('/^select (exists\(select \* from .passkeys.|.id. from .users. where .users.\..id. = \?)/', $query->sql) === 1) {
            $isRegistered = true;
            $user->passkeys()->create(['name' => 'First', 'credential_id' => 'first-passkey', 'credential' => []]);
        }
    });
    $this->get(route('security.edit'))->assertOk();

    expect($isRegistered)->toBeTrue()
        ->and($user->fresh()->two_factor_secret)->toBeNull()
        ->and($user->fresh()->two_factor_recovery_codes)->toBe($codes);
});
