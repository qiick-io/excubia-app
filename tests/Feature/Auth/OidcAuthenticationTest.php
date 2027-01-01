<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Actions\DeleteUserAction;
use App\Enums\RoleEnum;
use App\Models\Setting;
use App\Models\User;
use App\Services\OidcSettingsRepositoryService;
use App\Services\OidcSsoSettingsService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\StepUpOidcService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkeys;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\RpInitiatedLogoutService;
use Qiick\Oidc\Services\StepUpAuthenticationService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Qiick\Outbound\Testing\FakeHostResolver;
use Tests\TestCase;

require_once __DIR__.'/../../Support/StepUpFactorLockout.php';

/*
 * SSO through qiick/laravel-oidc (#356): Excubia's settings, linking, provisioning, second
 * factor, back-channel logout and SSO-only mode. The IdP is the package's in-memory fake: no
 * network.
 */

const FAKE_ISSUER = 'https://idp.example.com/realms/test';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

/**
 * Saves Settings → Application SSO values pointing at the fake IdP.
 *
 * @param  array<string, mixed>  $overrides
 */
function enableOidc(array $overrides = []): void
{
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true,
        'oidc_issuer' => FAKE_ISSUER,
        'oidc_client_id' => 'laravel-app',
        'oidc_client_secret' => 'fake-client-secret',
        'oidc_button_label' => 'Company SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
        ...$overrides,
    ]);
}

/**
 * Plays a whole SSO login: the button, the IdP's login with these id_token claims, the callback.
 *
 * @param  array<string, mixed>  $claims
 */
function signInThroughSso(TestCase $testCase, FakeIdentityProvider $identityProvider, array $claims = []): TestResponse
{
    $authorizationUrl = (string) $testCase->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');

    return $testCase->get($identityProvider->authorize($authorizationUrl, $claims));
}

function linkIdentity(User $user, string $subject, string $issuer = FAKE_ISSUER): UserIdentity
{
    return UserIdentity::query()->create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => $subject]);
}

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('accepts only fresh and sufficiently strong SSO confirmation from the linked identity', function (string $subject, int $secondsAgo, array $assurance, string $action, bool $isAccepted) {
    $this->freezeSecond();
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    config(['access.step_up.oidc_mfa_acr' => [FAKE_ISSUER => ['urn:example:mfa']]]);
    $user = User::factory()->create(['password' => null]);
    linkIdentity($user, 'linked-account');
    linkIdentity(User::factory()->create(), 'other-account');
    signInForConfirmation($this, $user);

    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Account', 'email' => 'changed@example.test',
        'username' => 'updated-account', 'locale' => 'en', 'timezone' => 'UTC',
    ];
    $context = match ($action) {
        'email' => $this->patchJson(route('profile.update'), $draft)->assertStatus(423)->json('context'),
        'delete' => $this->deleteJson(route('profile.destroy'))->assertStatus(423)->json('context'),
        'security' => $this->getJson(route('security.edit'))->assertStatus(423)->json('context'),
        default => $this->getJson(route('browser-sessions.index'))->assertStatus(423)->json('context'),
    };
    $this->postJson(route('access.step-up.begin'), ['context' => $context])
        ->assertOk()->assertExactJson(['methods' => ['identity_provider']]);
    $confirmation = $this->postJson(route('access.step-up.begin'), [
        'context' => $context, 'method' => 'identity_provider', 'typed_name' => $user->name,
    ])->assertOk();
    $confirmationUrl = $confirmation->json('redirect');
    parse_str((string) parse_url($confirmationUrl, PHP_URL_QUERY), $parameters);
    expect($parameters)->toMatchArray(['max_age' => '0', 'prompt' => 'login', 'code_challenge_method' => 'S256']);

    $this->get($identityProvider->authorize($confirmationUrl, [
        'sub' => $subject, 'auth_time' => Date::now()->subSeconds($secondsAgo)->unix(),
        ...$assurance,
    ]))->assertOk();
    $answer = $this->postJson(route('identity-confirmation.result'), ['attempt' => $confirmation->json('attempt')]);
    $this->assertAuthenticatedAs($user);

    if (! $isAccepted) {
        $answer->assertUnprocessable();
        $this->getJson(route('security.edit'))->assertStatus(423);
        $this->getJson(route('browser-sessions.index'))->assertStatus(423);
        $this->get(route('identity-confirmation.recover-passkey'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('settings/recover-passkey')
                ->where('canOpenSecurity', false)->where('canRestoreTotp', false)->where('canRestorePasskey', false));

        return;
    }

    $answer->assertOk()->assertJsonPath('method', 'identity_provider');
    $proof = $answer->json('proof');
    $this->postJson(route('identity-confirmation.result'), ['attempt' => $confirmation->json('attempt')])->assertAccepted();

    if ($action === 'email') {
        $this->patch(route('profile.update'), $draft, ['X-Identity-Confirmation' => $proof])->assertRedirect(route('profile.edit'));
        expect($user->fresh()->email)->toBe($draft['email']);
    } elseif ($action === 'delete') {
        $this->delete(route('profile.destroy'), ['typed_name' => $user->name], ['X-Identity-Confirmation' => $proof])->assertRedirect('/');
        expect(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();
    } else {
        $this->get(route('browser-sessions.index'))->assertOk();
    }
})->with([
    'same-account MFA for Sessions' => ['linked-account', 0, ['amr' => ['mfa']], 'sessions', true],
    'MFA for SSO-only email change' => ['linked-account', 0, ['amr' => ['mfa']], 'email', true],
    'hardware key for SSO-only deletion' => ['linked-account', 0, ['amr' => ['hwk']], 'delete', true],
    'exact issuer ACR for SSO-only email change' => ['linked-account', 0, ['acr' => 'urn:example:mfa'], 'email', true],
    'password only for SSO-only deletion' => ['linked-account', 0, ['amr' => ['pwd']], 'delete', false],
    'password only for Security' => ['linked-account', 0, ['amr' => ['pwd']], 'security', false],
    'password only for Sessions' => ['linked-account', 0, ['amr' => ['pwd']], 'sessions', false],
    'software key alone for SSO-only email change' => ['linked-account', 0, ['amr' => ['swk']], 'email', false],
    'OTP alone for SSO-only deletion' => ['linked-account', 0, ['amr' => ['otp']], 'delete', false],
    'unagreed ACR for SSO-only email change' => ['linked-account', 0, ['acr' => 'urn:example:other'], 'email', false],
    'different identity' => ['other-account', 0, ['amr' => ['mfa']], 'sessions', false],
    'stale identity' => ['linked-account', 120, ['amr' => ['mfa']], 'sessions', false],
]);

it('fails closed when the provider discovery document is invalid', function () {
    $idp = FakeIdentityProvider::fake()->withDiscovery(['issuer' => 'https://different.example.test']);
    enableOidc();
    $user = User::factory()->create(['password' => null]);
    linkIdentity($user, 'linked-account');
    signInForConfirmation($this, $user);

    $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'identity_provider'])
        ->assertUnprocessable();
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
    expect($idp->tokenRequestCount)->toBe(0);
});

it('refuses linked confirmation when the authorization response or token cannot be validated', function (string $fault) {
    $idp = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create(['password' => null]);
    linkIdentity($user, 'linked-account');
    signInForConfirmation($this, $user);

    $confirmation = $this->postJson(route('access.step-up.begin'), [
        'context' => 'recent', 'method' => 'identity_provider',
    ])->assertOk();
    $callback = $idp->authorize($confirmation->json('redirect'), [
        'sub' => 'linked-account', 'auth_time' => now()->unix(), 'amr' => ['mfa'],
    ]);
    if ($fault === 'issuer') {
        $callback .= '&iss='.rawurlencode('https://different.example.test');
    } elseif ($fault === 'missing token') {
        $idp->modifyTokenResponseUsing(fn (array $body): array => array_diff_key($body, ['id_token' => true]));
    } else {
        $idp->modifyTokenResponseUsing(fn (array $body): array => array_replace($body, ['id_token' => 'invalid-token']));
    }

    $this->get($callback)->assertOk();
    $this->postJson(route('identity-confirmation.result'), ['attempt' => $confirmation->json('attempt')])->assertUnprocessable();
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
})->with(['issuer', 'missing token', 'invalid token']);

it('does not exchange an identity confirmation code without the original nonce, issuer and linked account', function (?string $nonce, string $issuer, bool $isLinked = true) {
    $idp = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create();
    if ($isLinked) {
        linkIdentity($user, 'linked-account', $issuer);
    }
    $request = Request::create('/auth/oidc/callback?state=attempt');
    $request->setUserResolver(fn (): User => $user);
    $session = app('session')->driver();
    $session->put(StepUpOidcService::ATTEMPTS.'.attempt', $nonce);
    $request->setLaravelSession($session);
    app()->instance(Request::class, $request);

    expect(app(StepUpOidcService::class)->claims($issuer, 'unused-code', 'unused-verifier'))->toBeNull()
        ->and($idp->tokenRequestCount)->toBe(0);
})->with([
    'missing browser nonce' => [null, FAKE_ISSUER],
    'provider changed since confirmation started' => ['original-nonce', 'https://previous.example.test'],
    'no linked account' => ['original-nonce', FAKE_ISSUER, false],
]);

it('accepts an identity confirmation only from the account linked to the signed-in user', function (string $subject, ?string $confirmedSubject) {
    $idp = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'linked-account');
    linkIdentity(User::factory()->create(), 'colleague-account');
    $session = app('session')->driver();
    $bind = function (string $url) use ($user, $session): void {
        $request = Request::create($url);
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession($session);
        app()->instance(Request::class, $request);
    };
    $verifier = str_repeat('v', 64);

    $bind('/');
    $callback = $idp->authorize(app(StepUpOidcService::class)->redirect(FAKE_ISSUER, [
        'prompt' => 'login', 'max_age' => 0, 'state' => 'attempt', 'nonce' => 'original-nonce',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
    ]), ['sub' => $subject, 'auth_time' => now()->unix(), 'amr' => ['mfa']]);
    $bind($callback);

    expect(app(StepUpOidcService::class)->claims(FAKE_ISSUER, app(Request::class)->query('code'), $verifier)?->subject)->toBe($confirmedSubject)
        ->and($idp->tokenRequestCount)->toBe(1);
})->with([
    'the linked account' => ['linked-account', 'linked-account'],
    'the linked account of another user' => ['colleague-account', null],
]);

it('answers 404 on the redirect, callback and back-channel logout routes while SSO is off', function (Closure $arrange) {
    // The package's OIDC_* config points at a working IdP: only the settings may decide.
    $identityProvider = FakeIdentityProvider::fake();
    $arrange();

    expect(Config::boolean('oidc.routes.enabled'))->toBeTrue();

    $this->get('/auth/oidc/redirect')->assertNotFound();
    $this->get('/auth/oidc/callback?state=any&code=any')->assertNotFound();
    $this->post('/auth/oidc/backchannel-logout', [
        'logout_token' => $identityProvider->sign($identityProvider->logoutTokenClaims(), ['typ' => 'logout+jwt']),
    ])->assertNotFound();
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('canUseOidc', false)
        ->where('oidcRedirectUrl', null));
})->with([
    'never configured' => [fn () => null],
    'configured but switched off' => [fn () => enableOidc(['oidc_enabled' => false])],
    'switched on without a client id' => [fn () => enableOidc(['oidc_client_id' => null])],
    'client secret no longer decrypts' => [function () {
        enableOidc();
        Setting::query()->where('key', 'oidc_client_secret')->update(['value' => json_encode('not-encrypted')]);
    }],
]);

it('shows the SSO button only when SSO is enabled and fully configured', function () {
    enableOidc();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('canUseOidc', true)
        ->where('oidcButtonLabel', 'Company SSO')
        ->where('oidcRedirectUrl', route('oidc.redirect'))
        ->where('isPasswordLoginVisible', true));
});

it('stores the client secret encrypted and never shares it', function () {
    enableOidc();

    expect(Setting::query()->where('key', 'oidc_client_secret')->value('value'))->not->toBe('fake-client-secret')
        ->and(app(SettingsRepositoryService::class)->oidcClientSecret())->toBe('fake-client-secret');

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->get(route('project.security.edit'))
        ->assertDontSee('fake-client-secret')
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/authentication-security')
            ->missing('project.oidc_client_secret')
            ->where('project.has_oidc_client_secret', true)
            ->where('oidcCallbackUrl', url('/auth/oidc/callback'))
            ->where('oidcBackchannelLogoutUrl', url('/auth/oidc/backchannel-logout')));
});

it('sends the browser to the IdP with PKCE S256, the settings client id and the absolute session lifetime', function () {
    Http::preventStrayRequests();
    FakeIdentityProvider::fake();
    enableOidc();

    $location = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith(FAKE_ISSUER.'/protocol/openid-connect/auth?')
        ->and($query['client_id'] ?? null)->toBe('laravel-app')
        ->and($query['redirect_uri'] ?? null)->toBe(url('/auth/oidc/callback'))
        ->and($query['scope'] ?? null)->toBe('openid profile email')
        ->and($query['code_challenge_method'] ?? null)->toBe('S256')
        ->and($query['max_age'] ?? null)->toBe('86400');
});

it('accepts a previous IdP authentication within the allowed clock leeway', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'sub-recent');

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-recent',
        'auth_time' => Date::now()->subDay()->subSeconds(30)->getTimestamp(),
    ])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
});

it('refuses SSO if the requested authentication time is stale or missing', function (?int $authenticationAge) {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'sub-stale');

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-stale',
        'auth_time' => $authenticationAge === null ? null : Date::now()->subSeconds($authenticationAge)->getTimestamp(),
    ])->assertRedirect(route('login'));

    $this->assertGuest();
})->with(['stale' => [86461], 'missing' => [null]]);

it('signs in through a private IdP only with the private host opt-in', function (bool $isPrivateHostAllowed) {
    $host = 'private-idp.example.com';
    $issuer = "https://{$host}/realms/test";
    $identityProvider = FakeIdentityProvider::fake(
        $issuer,
        configOverrides: ['http.allow_private_hosts' => $isPrivateHostAllowed],
        hostResolver: (new FakeHostResolver)->with($host, ['10.0.0.5']),
    );
    enableOidc(['oidc_issuer' => $issuer]);
    $user = User::factory()->create();
    linkIdentity($user, 'sub-private', $issuer);

    if (! $isPrivateHostAllowed) {
        // Discovery is refused before the browser is sent anywhere near the IdP.
        expect((string) $this->get(route('oidc.redirect'))->headers->get('Location'))->not->toStartWith($issuer);
        $this->assertGuest();

        return;
    }

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-private'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
})->with([
    'refused by default' => [false],
    'allowed with the opt-in' => [true],
]);

it('signs in the user linked to the identity, whatever the email', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create(['email' => 'other@example.com']);
    linkIdentity($user, 'sub-abc');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->sole()->last_login_at)->not->toBeNull();
});

it('restores provider confirmation only after fresh linked SSO sign-in commits', function (bool $isFresh, bool $requiresLocalTotp): void {
    $this->freezeSecond();
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $secret = (new Google2FA)->generateSecretKey();
    $user = $requiresLocalTotp
        ? User::factory()->withTwoFactor()->create(['two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret)])
        : User::factory()->create();
    linkIdentity($user, 'linked-account');

    $readFailures = seedLockedStepUpFactors($user, StepUpMethodEnum::IdentityProvider, StepUpMethodEnum::Password);

    if ($requiresLocalTotp) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
    }

    $authenticationTime = $isFresh ? now()->unix() : now()->subSeconds(config()->integer('oidc.id_token.leeway_seconds') + 1)->unix();
    DB::transaction(function () use ($identityProvider, $authenticationTime, $requiresLocalTotp, $secret, $readFailures): void {
        $response = signInThroughSso($this, $identityProvider, ['sub' => 'linked-account', 'auth_time' => $authenticationTime]);

        if ($requiresLocalTotp) {
            $response->assertRedirect(route('two-factor.login'));
            $this->assertGuest();
            expect($readFailures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);
            $this->post(route('two-factor.login.store'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();
        } else {
            $response->assertRedirect('/dashboard');
        }

        expect($readFailures())->toBe([LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);
    });

    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe([$isFresh ? null : LOCKED_AUTHENTICATOR_FAILURES, LOCKED_AUTHENTICATOR_FAILURES]);
})->with([
    'fresh provider authentication' => [true, false],
    'reused provider session' => [false, false],
    'fresh provider authentication with local TOTP' => [true, true],
    'reused provider session with local TOTP' => [false, true],
]);

it('restores provider confirmation only when the TOTP sign-in promotes the parked identity', function (bool $isPromoted) {
    $this->freezeSecond();
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->withTwoFactor()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
    ]);
    linkIdentity($user, 'linked-account');

    $claims = ['sub' => 'linked-account', 'auth_time' => now()->unix()];
    signInThroughSso($this, $identityProvider, [...$claims, 'acr' => 'urn:qiick:loa:mfa'])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    $oidc = app(StepUpAuthenticationService::class);
    $session = app(Session::class);
    $previousIdentity = $oidc->ssoSessionIdentity($session);
    expect($previousIdentity?->subject)->toBe('linked-account');

    // Keep the readable SSO identity in the browser while starting another challenge as a guest.
    $session->forget(Auth::guard('web')->getName());
    Auth::forgetGuards();
    $this->assertGuest();

    if (! $isPromoted) {
        $otherUser = User::factory()->withTwoFactor()->create();
        linkIdentity($otherUser, 'other-account');
    }

    signInThroughSso($this, $identityProvider, [...$claims, 'sub' => $isPromoted ? 'linked-account' : 'other-account'])
        ->assertRedirect(route('two-factor.login'));
    expect($oidc->hasPendingSsoSession($session))->toBeTrue();

    // A parked identity for another account must stay distinct from the user completing TOTP.
    $readFailures = seedLockedStepUpFactors($user, StepUpMethodEnum::IdentityProvider);
    $this->withSession(['login.id' => $user->id])
        ->post(route('two-factor.login.store'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect($oidc->hasPendingSsoSession($session))->toBeFalse()
        ->and($oidc->hasSsoSessionState($session))->toBeTrue()
        ->and($oidc->ssoSessionIdentity($session))->toEqual($previousIdentity)
        ->and($readFailures())->toBe([$isPromoted ? null : LOCKED_AUTHENTICATOR_FAILURES]);
})->with([
    'same public identity fields, newly promoted session' => true,
    'same public identity fields, parked identity discarded' => false,
]);

it('links an account created with a mixed-case email to the lower-case SSO email', function () {
    // Users standard: the account stores its email lower-cased, which is how laravel-oidc matches it.
    $identityProvider = FakeIdentityProvider::fake();
    $user = User::factory()->create(['email' => ' SSO.User@Example.COM ']);

    enableOidc(['oidc_auto_link' => true]);
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-mixed-case', 'email' => 'sso.user@example.com'])
        ->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(User::query()->count())->toBe(1);
});

it('links an existing user by verified email only with auto-link on', function () {
    $identityProvider = FakeIdentityProvider::fake();
    $user = User::factory()->create(['email' => 'sso.user@example.com']);

    enableOidc();
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'No local account matches this SSO login. Ask an admin to create your user first.']);
    $this->assertGuest();

    // With JIT on, an existing account is still never linked or duplicated without auto-link.
    enableOidc(['oidc_jit_provisioning' => true]);
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'An account with this email exists but is not linked to SSO. Ask an admin to link it.']);
    $this->assertGuest();
    expect(User::query()->count())->toBe(1);

    enableOidc(['oidc_auto_link' => true]);
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->sole()->only(['user_id', 'issuer', 'subject']))
        ->toBe(['user_id' => $user->id, 'issuer' => FAKE_ISSUER, 'subject' => 'sub-abc']);
});

it('links admin-created accounts only after the person verifies the current email', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_auto_link' => true]);
    $create = fn (string $email): User => app(CreateUserAction::class)->execute(null, 'Ada', 'Lovelace', $email, null, 'Correct-Horse-Battery-9!', [RoleEnum::Reader->value]);
    $created = $create('created@example.com');
    $changed = $create('typo@example.com');
    $changed->markEmailAsVerified();
    $changed->update(['email' => 'changed@example.com']);

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-created', 'email' => 'created@example.com'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $created->markEmailAsVerified();
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-created', 'email' => 'created@example.com'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($created);
    auth()->logout();

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-changed', 'email' => 'changed@example.com'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $changed->markEmailAsVerified();
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-changed', 'email' => 'changed@example.com'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($changed);
});

it('refuses the login', function (Closure $arrange, array $claims) {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_auto_link' => true]);
    $arrange();
    $userCount = User::query()->count();
    $identityCount = UserIdentity::query()->count();

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc', ...$claims])
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(User::query()->count())->toBe($userCount)
        ->and(UserIdentity::query()->count())->toBe($identityCount);
})->with([
    'unverified email' => [fn () => User::factory()->create(['email' => 'sso.user@example.com']), ['email_verified' => false]],
    'unverified local email' => [fn () => User::factory()->unverified()->create(['email' => 'sso.user@example.com']), []],
    'email linked to another identity' => [fn () => linkIdentity(User::factory()->create(['email' => 'sso.user@example.com']), 'sub-other'), []],
    'inactive user by email' => [fn () => User::factory()->inactive()->create(['email' => 'sso.user@example.com']), []],
    'inactive user by identity' => [fn () => linkIdentity(User::factory()->inactive()->create(), 'sub-abc'), []],
    'unknown user with JIT off' => [fn () => null, []],
]);

it('creates an active reader without a password for an unknown user when JIT is on', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_jit_provisioning' => true]);

    signInThroughSso($this, $identityProvider, [
        'email' => 'New.Person@Example.com',
        'given_name' => 'Maria Luisa',
        'family_name' => 'Rossi',
    ])->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'new.person@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->getRoleNames()->all())->toBe([RoleEnum::Reader->value])
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->password)->toBeNull()
        ->and($user->is_active)->toBeTrue()
        ->and($user->first_name)->toBe('Maria Luisa')
        ->and($user->last_name)->toBe('Rossi')
        ->and($user->principal()->sole()->organisation_id)->toBe($user->organisation_id)
        ->and($user->identities()->sole()->subject)->toBe('fake-subject-1');
});

it('does not provision an unverified JIT identity', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_jit_provisioning' => true]);

    signInThroughSso($this, $identityProvider, ['email_verified' => false])
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('user_identities', 0);
    $this->assertDatabaseMissing('principals', ['type' => 'user']);
});

it('re-provisions a deleted account by email when JIT is on', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_jit_provisioning' => true]);
    $deleted = User::factory()->create(['email' => 'sso.user@example.com']);
    app(DeleteUserAction::class)->execute($deleted);

    signInThroughSso($this, $identityProvider)->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'sso.user@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->id)->not->toBe($deleted->id)
        ->and($user->trashed())->toBeFalse();
});

it('re-provisions a deleted SSO user and links the same subject to the new account', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_jit_provisioning' => true]);
    $deleted = User::factory()->create(['email' => 'sso.user@example.com']);
    linkIdentity($deleted, 'fake-subject-1');
    app(DeleteUserAction::class)->execute($deleted);

    expect(UserIdentity::query()->count())->toBe(0);

    signInThroughSso($this, $identityProvider)->assertRedirect('/dashboard');

    $user = User::query()->where('email', 'sso.user@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->id)->not->toBe($deleted->id)
        ->and($user->identities()->sole()->subject)->toBe('fake-subject-1')
        ->and($user->is_active)->toBeTrue();
});

it('auto-links a re-created account to the SSO subject after the old account was deleted', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_auto_link' => true]);
    $deleted = User::factory()->create(['email' => 'sso.user@example.com']);
    linkIdentity($deleted, 'fake-subject-1');
    app(DeleteUserAction::class)->execute($deleted);

    $recreated = User::factory()->create(['email' => 'sso.user@example.com']);

    signInThroughSso($this, $identityProvider)->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($recreated);
    expect(UserIdentity::query()->sole()->only(['user_id', 'subject']))
        ->toBe(['user_id' => $recreated->id, 'subject' => 'fake-subject-1']);
});

it('takes the last word of the name claim as the last name', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['oidc_jit_provisioning' => true]);

    signInThroughSso($this, $identityProvider, ['given_name' => null, 'family_name' => null, 'name' => 'Ada King Lovelace'])
        ->assertRedirect('/dashboard');

    expect(User::query()->where('email', 'sso.user@example.com')->sole()->only(['first_name', 'last_name']))
        ->toBe(['first_name' => 'Ada King', 'last_name' => 'Lovelace']);
});

it('runs the TOTP challenge unless the id_token proves MFA at the IdP', function (bool $isRequiredBySettings, array $claims, bool $isChallenged) {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['two_factor_required' => $isRequiredBySettings]);
    $user = User::factory()->withTwoFactor()->create();
    linkIdentity($user, 'sub-abc');

    $response = signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc', ...$claims]);

    if ($isChallenged) {
        $response->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        expect(session('login.id'))->toBe($user->id);
    } else {
        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }
})->with([
    'required by settings, no amr' => [true, [], true],
    'turned on by the user, no amr' => [false, [], true],
    'required by settings, requested MFA acr' => [true, ['acr' => 'urn:qiick:loa:mfa'], false],
    'required by settings, amr mfa without requested acr' => [true, ['amr' => ['pwd', 'mfa']], true],
    'required by settings, amr pwd only' => [true, ['amr' => ['pwd']], true],
]);

it('signs in a user without a second factor even when 2FA is required, who then has to set one up', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc(['two_factor_required' => true]);
    $user = User::factory()->create();
    linkIdentity($user, 'sub-abc');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
});

it('ends the Excubia session when the IdP logs the user out through the back channel', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'sub-abc');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc', 'sid' => 'idp-session-1'])->assertRedirect('/dashboard');
    $this->get(route('dashboard'))->assertOk();

    $this->post('/auth/oidc/backchannel-logout', [
        'logout_token' => $identityProvider->sign($identityProvider->logoutTokenClaims(['sub' => 'sub-abc', 'sid' => 'idp-session-1']), ['typ' => 'logout+jwt']),
    ])->assertOk();

    // First request after back-channel logout must already be a guest: the package places
    // EnsureOidcSessionIsActiveMiddleware before auth (beta.2+), so no app workaround.
    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
    $this->get(route('login'), ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])
        ->assertOk()->assertJsonPath('clearHistory', true);
});

it('asks the IdP to return from a logout through the state check to the login page', function () {
    Log::spy();
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    linkIdentity(User::factory()->create(), 'sub-abc');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');

    $endSessionUrl = (string) app(RpInitiatedLogoutService::class)->endSessionUrl(session()->driver());
    parse_str((string) parse_url($endSessionUrl, PHP_URL_QUERY), $parameters);
    $stateCookie = Cookie::queued('oidc_logout_state', null, '/auth/oidc');

    expect($parameters['post_logout_redirect_uri'] ?? null)->toBe(url('/auth/oidc/logged-out'))
        ->and($parameters['state'] ?? '')->not->toBe('')
        ->and($stateCookie)->not->toBeNull();

    $this->withCookie('oidc_logout_state', (string) $stateCookie?->getValue())
        ->get(route('oidc.logged-out', ['state' => $parameters['state']]))
        ->assertRedirect(route('login'));

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'post-logout return'));
});

it('keeps the session when the IdP logs out another of its sessions', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    linkIdentity(User::factory()->create(), 'sub-abc');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc', 'sid' => 'idp-session-1'])->assertRedirect('/dashboard');

    $this->post('/auth/oidc/backchannel-logout', [
        'logout_token' => $identityProvider->sign($identityProvider->logoutTokenClaims(['sub' => 'sub-abc', 'sid' => 'idp-session-2']), ['typ' => 'logout+jwt']),
    ])->assertOk();

    $this->get(route('dashboard'))->assertOk();
});

it('refuses a forged back-channel logout', function () {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    $forger = new FakeIdentityProvider(FAKE_ISSUER);

    $this->post('/auth/oidc/backchannel-logout', [
        'logout_token' => $forger->sign($forger->logoutTokenClaims(), ['typ' => 'logout+jwt']),
    ])->assertBadRequest();
});

describe('SSO-only mode', function () {
    beforeEach(function () {
        FakeIdentityProvider::fake();
        enableOidc(['oidc_only' => true]);
    });

    it('shows only the SSO button, and the local sign-in at ?local=1', function () {
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('canUseOidc', true)
            ->where('isPasswordLoginVisible', false));

        $this->get(route('login', ['local' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('isPasswordLoginVisible', true));
    });

    it('refuses a correct password of everyone but a super-admin with a second factor', function (Closure $makeUser) {
        $user = $makeUser();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
        expect(session('login.id'))->toBeNull();
    })->with([
        'admin with TOTP' => [fn () => assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::Admin->value)],
        'super-admin without a second factor' => [fn () => assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value)],
        // A passkey is a break-glass factor for the passkey login only: with a password and no
        // TOTP there is no second factor to challenge, so the password would be enough.
        'super-admin with a passkey but no TOTP' => [function () {
            $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
            $user->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'credential-'.$user->id, 'credential' => []]);

            return $user;
        }],
    ]);

    it('lets a super-admin with TOTP through to the two-factor challenge', function () {
        $user = assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::SuperAdmin->value);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        expect(session('login.id'))->toBe($user->id);
    });

    it('allows passkey logins of break-glass accounts only', function () {
        $passkeyFor = fn (User $user) => $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => 'credential-'.$user->id,
            'credential' => [],
        ]);

        $superAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
        $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

        expect(Passkeys::allowsLogin(new Request, $passkeyFor($superAdmin)))->toBeTrue()
            ->and(Passkeys::allowsLogin(new Request, $passkeyFor($admin)))->toBeFalse();
    });

    it('refuses a passkey whose user was deleted instead of throwing a TypeError', function () {
        $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
        $passkey = $user->passkeys()->create([
            'name' => 'Ada private laptop',
            'credential_id' => 'credential-orphan-'.$user->id,
            'credential' => [],
        ]);

        // A soft delete leaves the login link behind; the closure must refuse it, not throw.
        $user->delete();

        expect($passkey->fresh()->user)->toBeNull()
            ->and(Passkeys::allowsLogin(new Request, $passkey->fresh()))->toBeFalse();
    });

    it('reads the SSO switches of the package from Settings → Application', function () {
        $settings = app(SsoSettingsContract::class);

        expect($settings)->toBeInstanceOf(OidcSsoSettingsService::class)
            ->and($settings->isEnabled())->toBeTrue()
            ->and($settings->isSsoOnlyEnabled())->toBeTrue()
            ->and($settings->isUserProvisioningEnabled())->toBeFalse()
            ->and($settings->isAutoLinkEnabled())->toBeFalse()
            ->and($settings->isFrontChannelLogoutEnabled())->toBeFalse();

        enableOidc(['oidc_only' => false, 'oidc_jit_provisioning' => true, 'oidc_auto_link' => true]);

        expect($settings->isSsoOnlyEnabled())->toBeFalse()
            ->and($settings->isUserProvisioningEnabled())->toBeTrue()
            ->and($settings->isAutoLinkEnabled())->toBeTrue();
    });

    it('keeps password sign-in refused while the SSO-only setting cannot be read', function () {
        app()->instance(SsoSettingsContract::class, Mockery::mock(SsoSettingsContract::class, static function ($mock): void {
            $mock->allows('isSsoOnlyEnabled')->andThrow(new RuntimeException('settings store down'));
        }));
        $user = assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::Admin->value);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    });

    it('never locks anyone out while SSO itself is off', function () {
        enableOidc(['oidc_only' => true, 'oidc_enabled' => false]);
        $user = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
    });
});

it('validates the SSO settings', function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->put(route('project.security.update'), [
            'password_policy' => 'strong',
            'breach_check' => false,
            'login_max_attempts' => 5,
            'two_factor_required' => false,
            'oidc_enabled' => true,
            'oidc_issuer' => 'not a url',
            'oidc_client_id' => '',
            'oidc_client_secret' => '',
            'oidc_jit_provisioning' => 'maybe',
            'oidc_auto_link' => 'maybe',
            'oidc_only' => 'maybe',
        ])
        ->assertSessionHasErrors(['oidc_issuer', 'oidc_client_id', 'oidc_client_secret', 'oidc_jit_provisioning', 'oidc_auto_link', 'oidc_only']);
});

/** @return array<string, mixed> */
function ssoOnlySettings(array $overrides = []): array
{
    return [
        'password_policy' => 'strong', 'breach_check' => false, 'login_max_attempts' => 5, 'two_factor_required' => false,
        'oidc_enabled' => true, 'oidc_issuer' => FAKE_ISSUER, 'oidc_client_id' => 'laravel-app', 'oidc_client_secret' => 'fake-client-secret',
        'oidc_jit_provisioning' => false, 'oidc_auto_link' => false, 'oidc_only' => true,
        ...$overrides,
    ];
}

it('refuses SSO-only mode while no super-admin can still sign in locally', function (Closure $makeUser) {
    $this->confirmOrdinarySensitiveRequests();
    FakeIdentityProvider::fake();
    $makeUser();

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->put(route('project.security.update'), ssoOnlySettings())
        ->assertSessionHasErrors(['oidc_only']);

    expect(app(SettingsRepositoryService::class)->isOidcOnlyEnabled())->toBeFalse();
})->with([
    'nobody has a second factor' => [fn () => null],
    'an admin has one' => [fn () => assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::Admin->value)],
    'an inactive super-admin has one' => [fn () => assignTestRole(User::factory()->withTwoFactor()->create(['is_active' => false]), RoleEnum::SuperAdmin->value)],
    'a super-admin has TOTP but no password' => [fn () => assignTestRole(User::factory()->withTwoFactor()->create(['password' => null]), RoleEnum::SuperAdmin->value)],
]);

it('refuses SSO-only mode while the issuer does not answer', function (string $issuer) {
    $this->confirmOrdinarySensitiveRequests();
    FakeIdentityProvider::fake();
    Http::fake(['*' => Http::response(status: 503)]);

    $this->actingAs(assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::SuperAdmin->value))
        ->put(route('project.security.update'), ssoOnlySettings(['oidc_issuer' => $issuer]))
        ->assertSessionHasErrors(['oidc_issuer']);

    expect(app(SettingsRepositoryService::class)->isOidcOnlyEnabled())->toBeFalse();
})->with(['down' => ['https://down.example.com'], 'plain http on the server itself' => ['http://127.0.0.1:8765']]);

it('saves SSO-only mode with a break-glass super-admin and a live issuer, and stays editable during an outage', function () {
    $this->confirmOrdinarySensitiveRequests();
    FakeIdentityProvider::fake();
    $owner = assignTestRole(User::factory()->withTwoFactor()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($owner)->put(route('project.security.update'), ssoOnlySettings())->assertSessionHasNoErrors();
    expect(app(SettingsRepositoryService::class)->isOidcOnlyEnabled())->toBeTrue();

    Http::swap(new HttpFactory);
    Http::fake(['*' => Http::response(status: 503)]);
    $this->put(route('project.security.update'), ssoOnlySettings(['login_max_attempts' => 7]))->assertSessionHasNoErrors();
    expect(app(SettingsRepositoryService::class)->loginMaxAttempts())->toBe(7);

    $this->put(route('project.security.update'), ssoOnlySettings(['oidc_issuer' => 'https://other.example.com']))
        ->assertSessionHasErrors(['oidc_issuer']);
});

it('does not flash the OIDC client secret into the session on validation failure', function () {
    $this->confirmOrdinarySensitiveRequests();
    $clientSecret = 'oidc-secret-must-not-flash-'.Str::random(16);

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->put(route('project.security.update'), [
            'password_policy' => 'strong',
            'breach_check' => false,
            'login_max_attempts' => 5,
            'two_factor_required' => false,
            'oidc_enabled' => true,
            'oidc_issuer' => 'not a url',
            'oidc_client_id' => 'client',
            'oidc_client_secret' => $clientSecret,
            'oidc_jit_provisioning' => false,
            'oidc_auto_link' => false,
            'oidc_only' => false,
        ])
        ->assertSessionHasErrors(['oidc_issuer']);

    expect(json_encode(session()->all()))->not->toContain($clientSecret);
});

it('shows SSO-linked users in the user list', function () {
    linkIdentity(User::factory()->create(['first_name' => 'A', 'last_name' => 'linked']), 'sub-abc');

    $this->actingAs(assignTestRole(User::factory()->create(['first_name' => 'B', 'last_name' => 'local']), RoleEnum::Admin->value))
        ->get(route('users.index', ['sort' => 'name', 'direction' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('users.data.0.is_sso_linked', true)
            ->where('users.data.1.is_sso_linked', false));
});

it('throttles the redirect and callback routes', function (string $path) {
    foreach (range(1, 10) as $attempt) {
        $this->get($path)->assertNotFound();
    }

    $this->get($path)->assertTooManyRequests();
})->with(['/auth/oidc/redirect', '/auth/oidc/callback']);

it('prunes expired SSO logout revocations hourly on one server', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'oidc:prune-logout-revocations'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->onOneServer)->toBeTrue();
});

it('ends the IdP session as well when an SSO user logs out, and returns through the state check', function (bool $isInertia) {
    Log::spy();
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    linkIdentity(User::factory()->create(), 'sub-abc');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');

    $response = $this->post(route('logout'), headers: $isInertia ? ['X-Inertia' => 'true'] : []);

    $this->assertGuest();
    $response->assertRedirect(route('oidc.continue-logout'));
    $bridge = $this->get(route('oidc.continue-logout'), ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])
        ->assertOk()->assertJsonPath('clearHistory', true)->assertJsonPath('component', 'auth/sso-logout');
    $endSessionUrl = (string) $bridge->json('flash.oidcLogoutUrl');
    parse_str((string) parse_url($endSessionUrl, PHP_URL_QUERY), $parameters);
    expect($endSessionUrl)->toStartWith(FAKE_ISSUER.'/protocol/openid-connect/logout?')
        ->and($parameters)->toHaveKeys(['id_token_hint', 'client_id'])
        ->and($parameters['post_logout_redirect_uri'] ?? null)->toBe(url('/auth/oidc/logged-out'))
        ->and($parameters['state'] ?? '')->not->toBe('');
    $this->get(route('oidc.continue-logout'))->assertRedirect(route('login'));

    $stateCookie = $response->getCookie('oidc_logout_state');
    expect($stateCookie)->not->toBeNull();

    $this->withCookie('oidc_logout_state', (string) $stateCookie?->getValue())
        ->get(route('oidc.logged-out', ['state' => $parameters['state']]))
        ->assertRedirect(route('login'))
        ->assertCookieExpired('oidc_logout_state');

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'post-logout return'));
})->with(['user menu (Inertia)' => true, 'plain form' => false]);

it('logs out locally when the IdP logout is unavailable', function (Closure $breakLogout, string $destination = 'home') {
    $identityProvider = FakeIdentityProvider::fake();
    enableOidc();
    linkIdentity(User::factory()->create(), 'sub-abc');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect('/dashboard');
    $breakLogout($identityProvider);

    $this->post(route('logout'))->assertRedirect(route($destination));

    $this->assertGuest();
})->with([
    'no logout endpoint' => [function (FakeIdentityProvider $identityProvider): void {
        $identityProvider->withDiscovery(['end_session_endpoint' => null]);
        cache()->flush();
    }],
    // The session already ended before the logout route ran.
    'SSO switched off' => [fn () => enableOidc(['oidc_enabled' => false]), 'login'],
    'an unexpected error' => [fn () => app()->bind(RpInitiatedLogoutService::class, fn () => throw new RuntimeException('Settings unavailable'))],
]);

it('exposes the provider client secret only through clientSecret after laravel-oidc rc13', function (): void {
    enableOidc();

    expect(app(ProviderConfigurationRepositoryContract::class))->toBeInstanceOf(OidcSettingsRepositoryService::class);

    $configuration = app(ProviderConfigurationRepositoryContract::class)->configuration();

    expect($configuration->clientSecret())->toBe('fake-client-secret')
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});
