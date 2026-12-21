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

it('places Cancel then Security with a gap on the account recovery footer', function (): void {
    $this->actingAs(User::factory()->create());

    visit(route('identity-confirmation.recover-passkey', absolute: false))
        ->assertSee('Open Security to set up a passkey or an authenticator app.')
        ->assertScript(<<<'JS'
            () => {
                const cancel = document.querySelector('[data-test="recover-passkey-actions-cancel"]');
                const primary = document.querySelector('[data-test="recover-passkey-actions-primary"]');

                if (!cancel || !primary) {
                    return false;
                }

                const cancelBox = cancel.getBoundingClientRect();
                const primaryBox = primary.getBoundingClientRect();
                const overlap = !(
                    cancelBox.right <= primaryBox.left
                    || primaryBox.right <= cancelBox.left
                    || cancelBox.bottom <= primaryBox.top
                    || primaryBox.bottom <= cancelBox.top
                );
                const stacked = window.innerWidth < 640;
                const gap = stacked
                    ? cancelBox.top - primaryBox.bottom
                    : primaryBox.left - cancelBox.right;

                return !overlap
                    && cancel.textContent.trim() === 'Cancel'
                    && primary.textContent.trim() === 'Security'
                    && gap >= 8
                    && (stacked || cancelBox.left < primaryBox.left);
            }
            JS, true)
        ->assertNoJavaScriptErrors();
});
