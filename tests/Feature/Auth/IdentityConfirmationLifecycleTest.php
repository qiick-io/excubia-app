<?php

declare(strict_types=1);

use App\Jobs\RetryMcpOAuthGrantRevocationJob;
use App\Models\BrowserSession;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Notifications\IdentityConfirmationEndedNotification;
use App\Services\BrowserSessionTerminationOfferService;
use App\Services\SettingsRepositoryService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;
use Qiick\Oidc\Models\UserIdentity;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';
require_once __DIR__.'/../../Support/StepUpFactorLockout.php';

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

it('restores a lost authenticator app from a recovery-code sign-in and keeps other actions protected', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $oldCodes = signInWithSavedCode($this, $user);
    $readFailures = seedLockedStepUpFactors($user, StepUpMethodEnum::Totp);
    Notification::fake();
    expect($user->fresh()->recoveryCodes())->not->toContain($oldCodes[0]);
    $this->get(route('identity-confirmation.recover-passkey'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('canRestoreTotp', true));
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();
    app(BrowserSessionTerminationOfferService::class)->offer(request(), $user);
    session()->save();
    $this->postJson(route('security.revoke-other-browser-sessions'))->assertForbidden();

    $begin = route('identity-confirmation.begin-recovered-totp');
    $complete = route('identity-confirmation.complete-recovered-totp');
    $secret = $this->postJson($begin)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secret_key');
    $this->postJson($complete, ['code' => 'invalid'])->assertUnprocessable();
    expect(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe('JBSWY3DPEHPK3PXP');
    expect($readFailures())->toBe([LOCKED_AUTHENTICATOR_FAILURES]);
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30));
    $restored = $this->postJson($complete, ['code' => $code])->assertOk()->assertJsonCount(8, 'recovery_codes');
    useRecoveryBrowserCookie($this, $restored);

    expect($restored->json('recovery_codes'))->toBe($user->fresh()->recoveryCodes())
        ->and(array_intersect($oldCodes, $user->fresh()->recoveryCodes()))->toBe([])
        ->and(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);
    Notification::assertSentToTimes($user, AccountConfirmationChangedNotification::class, 1);
    $this->postJson($complete, ['code' => $code])->assertForbidden();
    $this->getJson(route('security.edit'))->assertStatus(423);
    identityProof($this, 'recent', 'totp', ['code' => $code]);
    $this->getJson(route('security.edit'))->assertOk();
});

it('enrolls a single verified passkey in a recovered browser and rejects use from an ordinary or impersonated session', function () {
    $ordinary = User::factory()->create();
    signInForConfirmation($this, $ordinary);
    $begin = route('identity-confirmation.begin-recovered-passkey');
    $complete = route('identity-confirmation.complete-recovered-passkey');
    $this->getJson($begin)->assertForbidden();
    $this->postJson($complete)->assertForbidden();
    auth()->guard('web')->logout();
    $this->flushSession();
    $user = User::factory()->create();
    $oldCodes = signInWithSavedCode($this, $user);
    Notification::fake();

    $this->withSession(['impersonated_by' => $ordinary->id])->getJson($begin)->assertForbidden();
    session()->forget('impersonated_by');
    session()->save();
    $options = $this->getJson($begin)->assertOk()->assertJsonPath('options.authenticatorSelection.userVerification', 'required')->json('options');
    $draft = ['name' => 'Restored key', 'credential' => confirmationCredential('cmVzdG9yZWQ', $options['challenge'])];
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(recordConfirmedPasskey(...));
    $restored = $this->postJson($complete, $draft)->assertOk()->assertJsonCount(8, 'recovery_codes');
    useRecoveryBrowserCookie($this, $restored);
    expect($user->passkeys()->sole()->name)->toBe('Restored key')
        ->and(array_intersect($oldCodes, $user->fresh()->recoveryCodes()))->toBe([]);
    Notification::assertSentToTimes($user, AccountConfirmationChangedNotification::class, 1);
    $this->postJson($complete, $draft)->assertForbidden();
    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertOk()->assertJsonPath('methods.0', 'passkey');
});

it('rejects recovered enrollment if account factors changed after sign-in', function () {
    $user = User::factory()->create();
    signInWithSavedCode($this, $user);
    app(GenerateNewRecoveryCodes::class)($user->fresh());

    $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertForbidden();
    $this->getJson(route('identity-confirmation.begin-recovered-passkey'))->assertForbidden();
});

it('allows proxy authorization with a recovered browser session and denies bearer and API credentials', function () {
    signInWithSavedCode($this, User::factory()->create());
    $page = route('identity-confirmation.recover-passkey');
    $passkey = route('identity-confirmation.complete-recovered-passkey');
    $basic = ['Authorization' => 'Basic '.base64_encode('proxy:fixture')];

    foreach ([['Authorization' => 'Bearer fixture'], [...$basic, 'X-Api-Key' => 'fixture']] as $headers) {
        $this->getJson($page, $headers)->assertForbidden();
        $this->postJson($passkey, [], $headers)->assertForbidden();
    }

    foreach ([$basic, ['Authorization' => 'Digest username="proxy"']] as $headers) {
        $this->get($page, $headers)->assertOk()
            ->assertInertia(fn ($page) => $page->where('canRestoreTotp', true)->where('canRestorePasskey', true));
        $this->postJson($passkey, [], $headers)->assertUnprocessable();
    }
});

it('issues a recovery batch on the first passkey, then restores one code after verified replacement enrollment', function () {
    config(['session.driver' => 'database']);
    app()->terminating(function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        Cookie::flushQueuedCookies();
        app()->forgetInstance('auth.driver');
        app()->forgetInstance('session.store');
    });

    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $login = ['email' => $user->email, 'password' => 'password'];
    $sessionName = config()->string('session.cookie');
    $other = $this->post(route('login.store'), $login)->assertRedirect(route('dashboard'));
    $current = $this->post(route('login.store'), $login)->assertRedirect(route('dashboard'));
    $otherCookies = [$sessionName => $other->getCookie($sessionName, decrypt: false)->getValue()];
    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertOk();
    useRecoveryBrowserCookie($this, $current);

    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->twice()->andReturnUsing(recordConfirmedPasskey(...));

    $this->getJson(route('identity-confirmation.recovery-options'))->assertForbidden();
    identityProof($this, 'recent');
    $challenge = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options.challenge');
    $draft = ['name' => 'First key', 'credential' => confirmationCredential('Zmlyc3Q', $challenge)];
    $context = $this->postJson(route('passkey.store'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertOk();
    $codes = $user->fresh()->recoveryCodes();
    expect($codes)->toHaveCount(8)
        ->and($credentials['key']->fresh()->revoked_at)->toBeNull()
        ->and($credentials['grant']->fresh()->revoked_at)->toBeNull();

    $challenge = $this->getJson(route('identity-confirmation.recovery-options'))->assertOk()->json('options.challenge');
    $draft = [
        'name' => 'Replacement', 'credential' => confirmationCredential('cmVwbGFjZW1lbnQ', $challenge),
        'replace_lost_passkey' => true,
    ];
    $context = $this->postJson(route('passkey.store'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, 'recovery_code', ['code' => $codes[0]])['proof'];
    $this->postJson(route('passkey.store'), [...$draft, 'name' => 'Changed draft'], ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    expect($credentials['key']->fresh()->revoked_at)->toBeNull()
        ->and($credentials['grant']->fresh()->revoked_at)->toBeNull();
    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertOk();

    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertOk();
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    expect($user->fresh()->recoveryCodes())->toHaveCount(8)->not->toContain($codes[0])
        ->and($credentials['key']->fresh()->revocationReason())->toBe(ApiKeyRevocationReasonEnum::Security)
        ->and($credentials['grant']->fresh()->revoked_at)->not->toBeNull()
        ->and($credentials['grant']->fresh()->revoked_by)->toBe($user->id)
        ->and($credentials['otherKey']->fresh()->revoked_at)->toBeNull();
    $this->get(route('dashboard'))->assertOk();
    $this->call('GET', route('dashboard'), cookies: $otherCookies)->assertRedirect(route('login'));
});

it('allows lost-passkey recovery for an SSO-linked account with confirmed TOTP and no usable local password', function () {
    $issuer = 'https://identity.example.test';
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true, 'oidc_only' => true, 'oidc_issuer' => $issuer,
        'oidc_client_id' => 'excubia-test', 'oidc_client_secret' => 'fake-client-secret',
    ]);
    $user = User::factory()->create([
        'password' => null,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ]);
    UserIdentity::query()->create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => 'linked-account']);
    $user->passkeys()->create(['name' => 'Lost key', 'credential_id' => 'bG9zdA', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $code = $user->recoveryCodes()[0];
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(recordConfirmedPasskey(...));
    signInForConfirmation($this, $user);

    $challenge = $this->getJson(route('identity-confirmation.recovery-options'))->assertOk()->json('options.challenge');
    $replacement = ['name' => 'Replacement', 'credential' => confirmationCredential('cmVwbGFjZW1lbnQ', $challenge), 'replace_lost_passkey' => true];
    $context = $this->postJson(route('passkey.store'), $replacement)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, 'recovery_code', ['code' => $code])['proof'];
    $this->postJson(route('passkey.store'), $replacement, ['X-Identity-Confirmation' => $proof])->assertOk();
    expect($user->passkeys()->where('name', 'Replacement')->exists())->toBeTrue()
        ->and($user->fresh()->recoveryCodes())->not->toContain($code);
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
    $this->get(route('login'), ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia\Inertia::getVersion()])
        ->assertOk()->assertJsonPath('clearHistory', true);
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

/** @return array<string, string> */
function passkeyProofHeaders(TestCase $test, string $url): array
{
    $context = $test->deleteJson($url)->assertStatus(423)->json('context');
    $start = $test->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'passkey'])->assertOk();

    return ['X-Identity-Confirmation' => $test->postJson(route('access.step-up.verify'), [
        'attempt' => $start->json('attempt'),
        'assertion' => confirmationCredential('a2V5', $start->json('public_key.challenge')),
    ])->assertOk()->json('proof')];
}

it('removes a passkey with the proof that same passkey confirmed', function () {
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    // The package rewrites the credential and its last use on every verified assertion.
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(function () use ($passkey) {
        $passkey->forceFill(['credential' => ['counter' => 1], 'last_used_at' => now()])->save();

        return $passkey;
    });
    signInForConfirmation($this, $user);
    $url = route('passkey.destroy', $passkey);
    $security = route('security.edit');

    $proof = passkeyProofHeaders($this, $url);
    $this->from($security)->delete($url, headers: $proof)->assertRedirect($security)->assertSessionHasNoErrors();
    expect($user->passkeys()->exists())->toBeFalse()
        ->and($credentials['grant']->fresh()->revoked_at)->not->toBeNull()
        ->and($credentials['grant']->fresh()->revoked_by)->toBe($user->id)
        ->and($credentials['key']->fresh()->revoked_at)->toBeNull();
    $this->get($security, $proof)->assertOk();
});

it('shows an error when removing a passkey succeeds but connected app revocation needs a retry', function () {
    Queue::fake();
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);
    $this->mock(AuditLoggerContract::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit storage unavailable'));
    signInForConfirmation($this, $user);
    $url = route('passkey.destroy', $passkey);
    $security = route('security.edit');

    $this->from($security)->delete($url, headers: passkeyProofHeaders($this, $url))
        ->assertRedirect($security)
        ->assertInertiaFlash('toast.type', 'error');

    expect($user->passkeys()->exists())->toBeFalse()
        ->and($credentials['grant']->fresh()->revoked_at)->toBeNull();
    Queue::assertPushed(RetryMcpOAuthGrantRevocationJob::class,
        fn (RetryMcpOAuthGrantRevocationJob $job): bool => $job->grantId === $credentials['grant']->public_id);
});

it('keeps the last passkey of an account that has no other way to sign in', function () {
    $user = User::factory()->create(['password' => null]);
    $passkey = $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'a2V5', 'credential' => []]);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()->andReturn($passkey);
    signInForConfirmation($this, $user);
    $url = route('passkey.destroy', $passkey);

    $this->from(route('security.edit'))->delete($url, headers: passkeyProofHeaders($this, $url))->assertSessionHasErrors('passkey');
    expect($user->passkeys()->exists())->toBeTrue();
});

it('lets the Security page reload its passkeys once after one is added', function () {
    $user = User::factory()->create();
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(recordConfirmedPasskey(...));
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    $security = route('security.edit');
    $reload = [
        'X-Inertia' => 'true', 'X-Inertia-Version' => Inertia\Inertia::getVersion(),
        'X-Inertia-Partial-Component' => 'settings/security', 'X-Inertia-Partial-Data' => 'passkeys,sessionTerminationOfferKey',
    ];

    $challenge = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options.challenge');
    $draft = ['name' => 'First key', 'credential' => confirmationCredential('Zmlyc3Q', $challenge)];
    $context = $this->postJson(route('passkey.store'), $draft)->assertStatus(423)->json('context');
    $this->postJson(route('passkey.store'), $draft, ['X-Identity-Confirmation' => identityProof($this, $context)['proof']])->assertOk();

    // The new passkey ended the confirmation: only the reload the page sends next is let through.
    $this->get($security)->assertRedirect(route('password.confirm'));
    $this->get($security, [...$reload, 'X-Inertia-Partial-Data' => 'passkeys,passwordRules'])->assertStatus(423);
    $this->get($security, $reload)->assertOk()->assertJsonCount(1, 'props.passkeys');
    $this->get($security, $reload)->assertStatus(423);
});
