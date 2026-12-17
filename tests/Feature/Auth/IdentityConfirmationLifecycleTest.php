<?php

declare(strict_types=1);

use App\Models\BrowserSession;
use App\Models\User;
use App\Notifications\IdentityConfirmationEndedNotification;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

/** Test encodings for the typed WebAuthn adapter. The framework verifier is mocked in these tests. */
function confirmationCredential(string $credentialId, string $challenge): array
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

    return [
        'id' => $credentialId,
        'rawId' => $credentialId,
        'type' => 'public-key',
        'response' => [
            'authenticatorData' => $encode(str_repeat("\0", 32)."\x05".str_repeat("\0", 4)),
            'clientDataJSON' => $encode(json_encode([
                'type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => 'http://localhost:8000',
            ], JSON_THROW_ON_ERROR)),
            'signature' => $encode('test-signature'),
        ],
    ];
}

function recordConfirmedPasskey(User $user, string $name, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): Passkey
{
    $passkey = $user->passkeys()->create([
        'name' => $name, 'credential_id' => rtrim(strtr(base64_encode($credential->rawId), '+/', '-_'), '='),
        'credential' => [],
    ]);
    event(new PasskeyRegistered($user, $passkey));

    return $passkey;
}

it('issues a recovery batch on the first passkey, then restores one code after verified replacement enrollment', function () {
    $user = User::factory()->create();
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->twice()->andReturnUsing(recordConfirmedPasskey(...));
    signInForConfirmation($this, $user);

    $this->getJson(route('identity-confirmation.recovery-options'))->assertForbidden();
    identityProof($this, 'recent');
    $challenge = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options.challenge');
    $draft = ['name' => 'First key', 'credential' => confirmationCredential('Zmlyc3Q', $challenge)];
    $context = $this->postJson(route('passkey.store'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertOk();
    $codes = $user->fresh()->recoveryCodes();
    expect($codes)->toHaveCount(8);

    $challenge = $this->getJson(route('identity-confirmation.recovery-options'))->assertOk()->json('options.challenge');
    $draft = [
        'name' => 'Replacement', 'credential' => confirmationCredential('cmVwbGFjZW1lbnQ', $challenge),
        'replace_lost_passkey' => true,
    ];
    $context = $this->postJson(route('passkey.store'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, 'recovery_code', ['code' => $codes[0]])['proof'];
    $this->postJson(route('passkey.store'), [...$draft, 'name' => 'Changed draft'], ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertOk();
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    expect($user->fresh()->recoveryCodes())->toHaveCount(8)->not->toContain($codes[0]);
});

it('preserves the passkey and password confirmation endpoints while using the shared verifier', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);
    signInForConfirmation($this, $user);

    $this->postJson(route('passkey.confirm'), ['credential' => []])->assertUnprocessable();
    $options = $this->getJson(route('passkey.confirm-options'))->assertOk()->json('options');
    expect($options['userVerification'])->toBe('required');
    $this->postJson(route('passkey.confirm'), ['credential' => confirmationCredential('a2V5', $options['challenge'])])->assertOk();
    $this->getJson(route('security.edit'))->assertOk();

    signInForConfirmation($this, User::factory()->create(['password' => null]));
    $this->getJson(route('passkey.confirm-options'))->assertForbidden();
    $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertUnprocessable();
});

it('uses the verified passkey identity when resetting its confirmation failure budget on sign-in', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(function () use ($passkey, $user) {
        event(new PasskeyVerified($user, $passkey));

        return $passkey;
    });
    $cookieName = config()->string('session.cookie');
    $page = $this->getJson(route('passkey.login-options'))->assertOk();
    $cookie = $page->getCookie($cookieName, false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $this->postJson(route('passkey.login'), [
        'credential' => confirmationCredential('a2V5', $page->json('options.challenge')),
    ])->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('requires a strong single-use proof to show saved codes after disabling TOTP on an account with a passkey', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);
    event(new TwoFactorAuthenticationDisabled($user));
    signInForConfirmation($this, $user);
    $url = route('two-factor.recovery-codes');
    $context = $this->getJson($url)->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    $start = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'passkey'])->assertOk();
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $start->json('attempt'),
        'assertion' => confirmationCredential('a2V5', $start->json('public_key.challenge')),
    ])->assertOk()->json('proof');

    $this->getJson($url, ['X-Identity-Confirmation' => $proof])->assertOk()->assertJsonCount(8);
    $this->getJson($url, ['X-Identity-Confirmation' => $proof])->assertStatus(423);
});

it('terminates the browser after the shared failure budget and sends the security notice', function (bool $mailUnavailable) {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);

    if ($mailUnavailable) {
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Test mail failure'));
        Log::spy();
    } else {
        Notification::fake();
    }

    for ($index = 1; $index <= 5; $index++) {
        $attempt = $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'password'])
            ->assertOk()->json('attempt');
        $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'incorrect'])
            ->assertStatus($index === 5 ? 401 : 422);
    }

    $this->assertGuest();
    if ($mailUnavailable) {
        Log::shouldHaveReceived('notice')->once();
    } else {
        Notification::assertSentTo($user, IdentityConfirmationEndedNotification::class,
            fn (IdentityConfirmationEndedNotification $notice): bool => $notice->via($user) === ['mail']
                && $notice->toMail($user)->actionUrl === route('login'));
    }
})->with([false, true]);

it('rejects malformed or out-of-window authenticator codes and rejects a replaced context reference', function () {
    $this->freezeSecond();
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ]);
    signInForConfirmation($this, $user);
    $this->postJson(route('access.step-up.begin'), ['context' => 'invalid-reference'])->assertForbidden();

    $totp = new Google2FA;
    $step = intdiv(now()->getTimestamp(), 30);
    $activeCodes = array_map(fn (int $offset): string => $totp->oathTotp('JBSWY3DPEHPK3PXP', $step + $offset), [-1, 0, 1]);
    $wrongCode = array_values(array_diff(['000000', '000001', '000002', '000003'], $activeCodes))[0];
    foreach (['malformed', $wrongCode] as $code) {
        $attempt = $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'totp'])
            ->assertOk()->json('attempt');
        $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'code' => $code])->assertUnprocessable();
    }
});

it('rejects a passkey when the authenticator verifier refuses the signed assertion', function () {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()
        ->andThrow(InvalidPasskeyException::make('Invalid assertion.'));
    signInForConfirmation($this, $user);
    $start = $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'passkey'])->assertOk();
    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $start->json('attempt'),
        'assertion' => confirmationCredential('a2V5', $start->json('public_key.challenge')),
    ])->assertUnprocessable();
    $this->getJson(route('security.edit'))->assertStatus(423);
});

it('limits password reset of the step-up budget to an actual local sign-in and ignores foreign passkey registration events', function () {
    $user = new GenericUser(['id' => 99999]);
    $passkey = new Passkey(['name' => 'Foreign fixture']);
    event(new Login('api_key', $user, false));
    event(new PasskeyRegistered($user, $passkey));

    expect(User::query()->count())->toBe(0);
    $this->assertDatabaseCount('access_step_up_states', 0);
});

it('signs out the current browser when its own session is revoked through settings', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $publicId = session(BrowserSession::SESSION_KEY);
    $url = route('browser-sessions.destroy', $publicId);
    $context = $this->deleteJson($url)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->delete($url, headers: ['X-Identity-Confirmation' => $proof])->assertRedirect(route('login'));
    $this->assertGuest();
});
