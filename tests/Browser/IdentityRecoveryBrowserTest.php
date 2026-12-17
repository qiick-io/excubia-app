<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

it('guides a recovered sign-in through authenticator enrollment and shows the new codes', function (string $mode): void {
    $this->freezeSecond();
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ]);
    app(GenerateNewRecoveryCodes::class)($user);
    $oldCode = $user->recoveryCodes()[0];

    $browser = visit(route('login', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $page->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->click('login using a recovery code')
        ->fill('#recovery_code', $oldCode)
        ->press('Continue')
        ->waitForText('Account recovery')
        ->assertPathIs(route('identity-confirmation.recover-passkey', absolute: false))
        ->press('Set up an authenticator app')
        ->assertVisible('#recovery-setup-key');

    $key = $page->value('#recovery-setup-key');
    $code = (new Google2FA)->oathTotp($key, intdiv(now()->unix(), 30));
    $page->fill('#recovery-totp-code', $code)
        ->press('Confirm')
        ->waitForText('Save these new recovery codes.')
        ->assertSee($user->fresh()->recoveryCodes()[0])
        ->assertDontSee($oldCode)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
