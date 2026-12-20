<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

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
    $this->get($security)->assertOk();

    app(EnableTwoFactorAuthentication::class)($user);
    Event::fake([TwoFactorAuthenticationDisabled::class]);
    $this->withSession(['identity_confirmation.security_continuation' => true]);
    $this->get($security)->assertOk();
    expect($user->fresh()->two_factor_secret)->not->toBeNull();

    // A later visit finds the enrollment unfinished.
    identityProof($this, 'recent');
    $this->travel(2)->seconds();
    $this->get($security)->assertOk();
    expect($user->fresh()->two_factor_secret)->toBeNull()->and($user->fresh()->two_factor_recovery_codes)->toBeNull();
    Event::assertNotDispatched(TwoFactorAuthenticationDisabled::class);
});
