<?php

declare(strict_types=1);

use App\Actions\RevokeAccountMcpOAuthGrantsAction;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\RetryMcpOAuthGrantRevocationJob;
use App\Jobs\RevokeUserMcpOAuthGrantsJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Mcp\McpOAuthAuditService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\StepUpFactorsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\VerifyPasskey;
use PragmaRX\Google2FA\Google2FA;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;
use Qiick\McpOAuth\Contracts\ConsentStepUpContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Events\McpRefreshTokenReusedEvent;
use Qiick\McpOAuth\McpOAuthServer;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

beforeEach(function (): void {
    config(['app.url' => 'http://localhost', 'session.secure' => false]);
    $this->withoutVite()->seed(PermissionSeeder::class);
});

function lifecycleGrant(User $owner, array $attributes = []): ApiKey
{
    return ApiKey::factory()->create($attributes + [
        'owner_id' => $owner->id,
        'organisation_id' => $owner->organisation_id,
        'oauth_client_id' => (string) Str::uuid(),
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
    ]);
}

function lifecycleTokens(ApiKey $grant): void
{
    DB::table('oauth_access_tokens')->insert([
        'id' => $grant->public_id, 'user_id' => $grant->owner_id, 'client_id' => $grant->oauth_client_id,
        'grant_binding_id' => $grant->public_id, 'revoked' => false,
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => $grant->public_id, 'access_token_id' => $grant->public_id, 'revoked' => false,
    ]);
}

require_once __DIR__.'/../../Support/IdentityConfirmation.php';
require_once __DIR__.'/../../Support/PendingMcpRevocation.php';

function lifecycleTotp(User $user): void
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ])->save();
}

function lifecycleCode(): string
{
    return (new Google2FA)->oathTotp('JBSWY3DPEHPK3PXP', intdiv(now()->unix(), 30));
}

function lifecycleProof(TestCase $test, string $url): string
{
    $context = $test->deleteJson($url)->assertStatus(423)->json('context');

    return identityProof($test, $context, 'password_and_totp', ['password' => 'password', 'code' => lifecycleCode()])['proof'];
}

it('keeps a held personal revoke pending until it appears in the 30 day history', function (): void {
    $this->confirmOrdinarySensitiveRequests();
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    $other = lifecycleGrant(User::factory()->create(), ['revoked_at' => now()]);
    $old = lifecycleGrant($owner, ['revoked_at' => now()->subDays(30)->subSecond()]);
    lifecycleTokens($grant);
    holdTestMcpRevocation($grant, $owner, RevocationReasonEnum::User);

    $this->actingAs($owner)->get(route('connected-apps.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('pendingRevocations', [$grant->public_id]));
    $this->deleteJson(route('connected-apps.destroy', $grant->public_id))->assertConflict();
    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $this->get(route('connected-apps.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connectedApps.0.id', $grant->public_id)->where('pendingRevocations', [$grant->public_id])->has('revokedApps', 0));

    $this->travel(6)->minutes();
    $this->artisan('mcp-oauth:complete-revocations')->assertSuccessful();
    expect($grant->fresh()->revoked_by)->toBe($owner->id);
    $this->get(route('connected-apps.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('connectedApps', 0)->has('pendingRevocations', 0)->has('revokedApps', 1)
        ->where('revokedApps.0.id', $grant->public_id)->where('revokedApps.0.revocationReason', 'user'));
    $this->assertDatabaseHas('api_keys', ['public_id' => $old->public_id]);
    $this->assertDatabaseHas('api_keys', ['public_id' => $other->public_id]);
});

it('revokes grants and both token types on account security changes while preserving unrelated access', function (string $operation, string $reason): void {
    $owner = User::factory()->create();
    $other = lifecycleGrant(User::factory()->create());
    $foreignOrganisation = Organisation::query()->forceCreate(['name' => 'Other organisation']);
    $grant = lifecycleGrant($owner);
    $crossOrganisation = lifecycleGrant($owner, ['organisation_id' => $foreignOrganisation->id]);
    $personal = ApiKey::factory()->create(['owner_id' => $owner->id]);
    $actor = $owner;
    lifecycleTokens($grant);
    lifecycleTokens($crossOrganisation);
    lifecycleTotp($owner);

    if ($operation === 'recover factor') {
        $this->freezeSecond();
        signInWithSavedCode($this, $owner);
        $secret = $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertOk()->json('secret_key');
        $complete = route('identity-confirmation.complete-recovered-totp');
        $this->postJson($complete, ['code' => 'invalid'])->assertUnprocessable();
        expect($grant->fresh()->revoked_at)->toBeNull();
        $code = (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30));
        $this->postJson($complete, ['code' => $code])->assertOk();
    } elseif ($operation === 'disable factor' || $operation === 'reset factor') {
        signInForConfirmation($this, $owner);
        $route = route($operation === 'disable factor' ? 'two-factor.disable' : 'two-factor.enable');
        $method = $operation === 'disable factor' ? 'DELETE' : 'POST';
        $draft = $operation === 'disable factor' ? [] : ['force' => true];
        $context = $this->json($method, $route, $draft)->assertStatus(423)->json('context');
        $proof = identityProof($this, $context, 'password_and_totp', ['password' => 'password', 'code' => lifecycleCode()])['proof'];
        $headers = ['X-Identity-Confirmation' => $proof];
        ($method === 'DELETE' ? $this->delete($route, $draft, $headers) : $this->post($route, $draft, $headers))->assertRedirect();
    } else {
        $this->confirmOrdinarySensitiveRequests();
        if ($operation === 'admin revoke') {
            $actor = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
            signInForConfirmation($this, $actor);
            $this->post(route('users.revoke-browser-sessions', $owner))->assertRedirect();
        } else {
            signInForConfirmation($this, $owner);
            $this->delete(route('browser-sessions.destroy'))->assertRedirect(route('login'));
        }
    }

    foreach ([$grant, $crossOrganisation] as $affected) {
        $revoked = $affected->fresh();
        expect($revoked->revocation_reason)->toBe($reason)
            ->and($revoked->revoked_by)->toBe($actor->id);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $affected->public_id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $affected->public_id, 'revoked' => true]);
    }
    expect($other->fresh()->revoked_at)->toBeNull();
    // Account recovery also revokes the person's own API keys; the other changes keep them.
    if ($operation === 'recover factor') {
        expect($personal->fresh()->revoked_at)->not->toBeNull();
    } else {
        expect($personal->fresh()->revoked_at)->toBeNull();
    }
    if (str_starts_with($reason, 'two_factor_')) {
        $entry = Activity::query()->where('event', 'two_factor_changed')->sole();
        expect($entry->causer?->is($owner))->toBeTrue()
            ->and($entry->subject?->is($owner))->toBeTrue()
            ->and($entry->properties->get('reason'))->toBe($reason);
    }
})->with([
    'global sign-out' => ['sign out', 'signed_out_everywhere'],
    'factor disable' => ['disable factor', 'two_factor_disabled'],
    'factor reset' => ['reset factor', 'two_factor_reset'],
    'factor recovery' => ['recover factor', 'two_factor_reset'],
    'administrator revocation' => ['admin revoke', 'sessions_revoked'],
]);

it('records refresh reuse with the public grant and affected token count', function (): void {
    $client = (string) Str::uuid();
    $grant = (string) Str::uuid();
    event(new McpRefreshTokenReusedEvent($client, 'pseudonymous-subject', $grant, 2));

    $entry = Activity::query()->where('event', 'oauth_refresh_token_reused')->sole();
    expect($entry->properties->all())->toBeSameJson(['client_id' => $client, 'revoked_token_count' => 2, 'grant_id' => $grant, 'actor_kind' => 'unattended'])
        ->and($entry->causer_id)->toBeNull();
});

it('signs out the browser and retries the failed grant without revoking a later connection', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    lifecycleTokens($grant);
    $this->mock(AuditLoggerContract::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit storage unavailable'));

    signInForConfirmation($this, $owner);
    $url = route('browser-sessions.destroy');
    $context = $this->deleteJson($url)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->delete($url, headers: ['X-Identity-Confirmation' => $proof])
        ->assertRedirect(route('login'))->assertInertiaFlash('toast.type', 'warning');
    $this->assertGuest();
    expect($grant->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $retry = Queue::pushed(RetryMcpOAuthGrantRevocationJob::class)->sole();
    expect($retry->grantId)->toBe($grant->public_id);
    $later = lifecycleGrant($owner);
    app()->bind(AuditLoggerContract::class, McpOAuthAuditService::class);
    app()->call([$retry, 'handle']);

    expect($grant->fresh()->revocation_reason)->toBe('signed_out_everywhere')
        ->and($grant->fresh()->revoked_by)->toBe($owner->id)
        ->and($later->fresh()->revoked_at)->toBeNull();
});

it('queues the entire account when an OAuth revocation fails before grants can be read', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $administrator = User::factory()->create();
    $grant = lifecycleGrant($owner);
    $this->app->instance(GrantStoreContract::class, Mockery::mock(AccountGrantStoreContract::class)
        ->shouldReceive('activeAcrossOrganisationsForUser')->twice()->andThrow(new RuntimeException('Primary unavailable'))->getMock());

    expect(app(RevokeAccountMcpOAuthGrantsAction::class)
        ->execute($owner, RevocationReasonEnum::SessionsRevoked, actor: $administrator))->toBeFalse();
    $retry = Queue::pushed(RevokeUserMcpOAuthGrantsJob::class)->sole();
    expect($retry->userId)->toBe($owner->id);
    expect(fn () => app()->call([$retry, 'handle']))->toThrow(RuntimeException::class, 'Primary unavailable');
    Queue::assertPushed(RevokeUserMcpOAuthGrantsJob::class, 1);
    app()->alias(McpOAuthGrantService::class, GrantStoreContract::class);
    app()->call([$retry, 'handle']);

    expect($grant->fresh()->revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBe($administrator->id);
});

it('leaves the actor empty when a queued account revocation has no initiator', function (): void {
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);

    $job = new RevokeUserMcpOAuthGrantsJob($owner->id, RevocationReasonEnum::SessionsRevoked);
    app()->call([$job, 'handle']);

    expect($grant->fresh()->revocation_reason)->toBe('sessions_revoked')
        ->and($grant->fresh()->revoked_by)->toBeNull();
});

it('logs account and individual grant failures after the queue exhausts retries', function (): void {
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => $context['user_id'] === 123);
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => $context['grant_id'] === 'test-grant');
    (new RevokeUserMcpOAuthGrantsJob(123, RevocationReasonEnum::SessionsRevoked))->failed();
    (new RetryMcpOAuthGrantRevocationJob('test-grant', RevocationReasonEnum::SessionsRevoked))->failed();
});

it('confirms MCP consent with the methods allowed by the owner’s enrolled factors and browser session', function (array $methods, ?string $restrictedSession, string $scope): void {
    $this->freezeSecond();
    config(['mcp-oauth.bind_consent_to_browser' => false]);
    $hasTotp = in_array('password_and_totp', $methods, true);
    $owner = assignTestRole(($hasTotp ? User::factory()->withTwoFactor() : User::factory())->create(), RoleEnum::SuperAdmin->value);
    if ($hasTotp) {
        lifecycleTotp($owner);
    }

    if (in_array('passkey', $methods, true)) {
        $owner->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    }

    signInForConfirmation($this, $owner);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Test MCP client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
    $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use '.$scope,
    ]))->assertOk();

    $draft = ['auth_token' => session('authToken'), 'scopes' => [$scope]];
    $context = $this->postJson('/oauth/authorize', $draft)->assertStatus(423)->json('context');
    $begin = route('access.step-up.begin');
    $this->postJson($begin, ['context' => $context])
        ->assertOk()->assertExactJson(['methods' => $methods]);

    if ($methods !== ['password']) {
        $this->postJson($begin, ['context' => $context, 'method' => 'password'])->assertForbidden();
        $this->postJson($begin, ['context' => $context, 'method' => 'recovery_code'])->assertForbidden();
    }

    if ($methods === ['passkey']) {
        $this->assertDatabaseCount('oauth_auth_codes', 0);

        return;
    }

    $proof = $hasTotp
        ? identityProof($this, $context, 'password_and_totp', ['password' => 'password', 'code' => lifecycleCode()])
        : identityProof($this, $context);
    $headers = [RequireIdentityConfirmationMiddleware::PROOF => $proof['proof']];

    if ($restrictedSession !== null) {
        $isImpersonated = $restrictedSession === 'impersonated';
        $this->withSession($isImpersonated
            ? ['impersonated_by' => User::factory()->create()->id]
            : [StepUpFactorsService::RECOVERED_SIGN_IN => true]);
        session()->save();
        $this->postJson($begin, ['context' => $context])->assertForbidden();
        $this->postJson('/oauth/authorize', $draft, $headers)->assertStatus($isImpersonated ? 403 : 423);
        $this->assertDatabaseCount('oauth_auth_codes', 0);

        return;
    }

    $this->post('/oauth/authorize', $draft, $headers)->assertRedirectContains($callback.'?code=');
})->with([
    'password-only owner' => [['password'], null],
    'passkey owner' => [['passkey'], null],
    'TOTP owner' => [['password_and_totp'], null],
    'passkey and TOTP owner' => [['passkey', 'password_and_totp'], null],
    'impersonated session' => [['password'], 'impersonated'],
    'recovered session' => [['password_and_totp'], 'recovered'],
])->with(['read consent' => 'projects:read', 'write consent' => 'reports:write']);

it('requires a new MFA sign-in by the linked provider identity for SSO-only OAuth consent', function (string $subject, array $assurance, ?int $secondsAgo, bool $isAccepted, string $attemptedBypass = '', bool $shouldRequestAcr = true): void {
    $this->freezeSecond();
    config(['mcp-oauth.bind_consent_to_browser' => false]);
    $issuer = 'https://idp.example.com';
    $provider = FakeIdentityProvider::fake($issuer);
    config(['access.step_up.oidc_mfa_acr' => $shouldRequestAcr ? [$issuer => ['urn:qiick:loa:mfa']] : []]);
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true, 'oidc_issuer' => $issuer, 'oidc_client_id' => $provider->clientId,
        'oidc_client_secret' => $provider->clientSecret, 'oidc_only' => true,
    ]);
    $owner = assignTestRole(User::factory()->create(['password' => null]), RoleEnum::SuperAdmin->value);
    $otherOwner = $attemptedBypass === 'other user' ? assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value) : null;
    UserIdentity::query()->create(['user_id' => $owner->id, 'issuer' => $issuer, 'subject' => 'linked-account']);
    signInForConfirmation($this, $owner);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'SSO consent client', 'redirect_uris' => [$callback], 'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
    $authorizeUrl = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(), 'scope' => 'mcp:use projects:read',
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
    ]);
    $this->get($authorizeUrl)->assertOk();
    $authToken = session('authToken');
    $approval = ['auth_token' => $authToken, 'scopes' => ['projects:read']];
    $context = ['context' => $this->postJson('/oauth/authorize', $approval)->assertStatus(423)->json('context')];
    $endpoint = route('access.step-up.begin');
    $this->postJson($endpoint, $context + ['can_use_passkey' => true])
        ->assertOk()->assertJsonPath('methods', ['identity_provider']);
    $start = $this->postJson($endpoint, $context + ['method' => 'identity_provider'])->assertOk();
    $cookie = $start->getCookie(config('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    parse_str((string) parse_url($start->json('redirect'), PHP_URL_QUERY), $query);
    expect($query['prompt'])->toBe('login')->and($query['max_age'])->toBe('0')
        ->and($query['acr_values'] ?? null)->toBe($shouldRequestAcr ? 'urn:qiick:loa:mfa' : null);
    $claims = ['sub' => $subject] + $assurance;
    if ($secondsAgo === null) {
        $claimsWithoutAuthTime = $provider->idTokenClaims($claims + ['nonce' => $query['nonce']]);
        unset($claimsWithoutAuthTime['auth_time']);
        $provider->modifyTokenResponseUsing(fn (array $response): array => array_replace($response, [
            'id_token' => $provider->sign($claimsWithoutAuthTime),
        ]));
    } else {
        $claims['auth_time'] = now()->unix() - $secondsAgo;
    }
    $callbackUrl = $provider->authorize($start->json('redirect'), $claims);
    if ($attemptedBypass === 'cancelled') {
        $callbackUrl = route('oidc.callback', ['state' => $query['state'], 'error' => 'access_denied']);
    }
    if ($attemptedBypass === 'impersonation at callback') {
        $this->withSession(['impersonated_by' => User::factory()->create()->id]);
        session()->save();
    }
    if ($attemptedBypass === 'superseded consent') {
        $this->get($authorizeUrl)->assertOk();
    }
    $this->get($callbackUrl)->assertOk();
    if ($attemptedBypass === 'stale') {
        $this->travel(4)->minutes();
    }
    $answer = $this->postJson(route('identity-confirmation.result'), ['attempt' => $start->json('attempt')]);
    if ($isAccepted) {
        $proof = $answer->assertOk()->json('proof');
        $headers = ['X-Identity-Confirmation' => $proof];
        switch ($attemptedBypass) {
            case 'stale':
                $this->travel(1)->minute();
                $this->postJson('/oauth/authorize', $approval, $headers)->assertStatus(423);
                break;
            case 'other user':
                signInForConfirmation($this, $otherOwner);
                $this->postJson('/oauth/authorize', $approval, $headers)->assertForbidden();
                break;
            case 'impersonation':
                $this->withSession(['impersonated_by' => User::factory()->create()->id])
                    ->postJson('/oauth/authorize', $approval, $headers)->assertForbidden();
                break;
            case 'replay':
                $this->postJson('/oauth/authorize', array_replace($approval, ['scopes' => ['reports:read']]), $headers)
                    ->assertStatus(423);
                $this->post('/oauth/authorize', $approval, $headers)->assertRedirectContains('code=');
                $this->postJson('/oauth/authorize', $approval, $headers)->assertStatus(423);
                break;
            default:
                $this->post('/oauth/authorize', $approval, $headers)->assertRedirectContains('code=');
                $this->postJson(route('identity-confirmation.result'), ['attempt' => $start->json('attempt')])->assertAccepted();
        }
    } else {
        $answer->assertStatus($attemptedBypass === 'impersonation at callback' ? 403 : 422);
        $this->postJson('/oauth/authorize', $approval)->assertStatus($attemptedBypass === 'impersonation at callback' ? 403 : 423);
    }
})->with([
    'accepted AMR' => ['linked-account', ['amr' => ['hwk', 'mfa']], 0, true, '', false],
    'accepted ACR' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, true],
    'MFA AMR with a different ACR' => ['linked-account', ['amr' => ['mfa'], 'acr' => 'urn:qiick:loa:pwd'], 0, true],
    'password only' => ['linked-account', ['amr' => ['pwd'], 'acr' => 'urn:qiick:loa:pwd'], 0, false],
    'OTP only' => ['linked-account', ['amr' => ['otp']], 0, false, '', false],
    'hardware key only' => ['linked-account', ['amr' => ['hwk']], 0, true, '', false],
    'software key only' => ['linked-account', ['amr' => ['swk']], 0, false, '', false],
    'password and OTP without explicit MFA' => ['linked-account', ['amr' => ['pwd', 'otp']], 0, false, '', false],
    'missing authentication time' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], null, false],
    'at OIDC clock leeway' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 30, true],
    'outside OIDC clock leeway' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 31, false],
    'different account' => ['other-account', ['acr' => 'urn:qiick:loa:mfa'], 0, false],
    'cancelled at the provider' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, false, 'cancelled'],
    'impersonation by the callback' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, false, 'impersonation at callback'],
    'superseded consent at the callback' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, false, 'superseded consent'],
    'stale proof' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, true, 'stale'],
    'proof from another user' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, true, 'other user'],
    'proof while impersonating' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, true, 'impersonation'],
    'replayed proof' => ['linked-account', ['acr' => 'urn:qiick:loa:mfa'], 0, true, 'replay'],
]);

it('cannot obtain an approval proof with an incorrect local password', function (): void {
    $owner = User::factory()->create();
    lifecycleTotp($owner);
    signInForConfirmation($this, $owner);
    $approval = ['auth_token' => Str::random(40), 'scopes' => ['projects:write']];
    $context = $this->postJson('/oauth/authorize', $approval)->assertStatus(423)->json('context');
    $start = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])->assertOk();
    $this->postJson(route('access.step-up.verify'), ['attempt' => $start->json('attempt'), 'password' => 'wrong-password', 'code' => lifecycleCode()])
        ->assertUnprocessable()->assertJsonMissingPath('proof');
});

it('refuses to accept an unknown OAuth purpose through the package confirmation contract', function (): void {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);

    expect(fn () => app(ConsentStepUpContract::class)->ensureConfirmed(request(), $user, 'unknown', 'fixture'))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(423));
});

it('filters and counts organisation grants and requires fresh step-up for an exact, unprotected grant', function (): void {
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $protected = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    $sibling = lifecycleGrant($owner, ['oauth_client_id' => $grant->oauth_client_id, 'revoked_at' => now(), 'revocation_reason' => 'sessions_revoked']);
    $protectedGrant = lifecycleGrant($protected);
    $foreign = Organisation::query()->forceCreate(['name' => 'Other organisation']);
    $foreignGrant = lifecycleGrant($owner, ['organisation_id' => $foreign->id, 'oauth_client_id' => $grant->oauth_client_id]);
    lifecycleTokens($grant);
    lifecycleTotp($administrator);

    $organisation = $administrator->organisation_id;
    $overview = route('mcp-oauth.admin.grants.index', ['organisationId' => $organisation]);
    $revoke = fn (ApiKey $target): string => route('mcp-oauth.admin.grants.destroy', [$organisation, $target->public_id]);
    $this->actingAs($owner)->getJson($overview)->assertForbidden();
    signInForConfirmation($this, $administrator);
    $this->getJson($overview)->assertOk()
        ->assertJsonPath('counts', ['active' => 2, 'revoked' => 1])->assertJsonCount(3, 'grants');
    $this->getJson($overview.'?status=active')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'grants');
    $this->getJson($overview.'?'.http_build_query(['status' => 'revoked', 'user' => $owner->public_id, 'client' => $grant->oauth_client_id]))
        ->assertOk()->assertJsonCount(1, 'grants')->assertJsonPath('grants.0.id', $sibling->public_id)
        ->assertJsonPath('grants.0.userId', $owner->public_id)->assertJsonPath('grants.0.revocationReason', 'security')
        ->assertJsonPath('total', 1)->assertJsonPath('counts', ['active' => 1, 'revoked' => 1]);
    $this->getJson(route('mcp-oauth.admin.grants.index', ['organisationId' => $foreign->id]))->assertForbidden();
    $this->deleteJson(route('mcp-oauth.admin.grants.destroy', [$foreign->id, $foreignGrant->public_id]))->assertForbidden();
    $this->deleteJson($revoke($foreignGrant))->assertNotFound();
    $this->deleteJson($revoke($protectedGrant))->assertForbidden();
    $this->withSession(['auth.password_confirmed_at' => now()->unix()])->deleteJson($revoke($grant))->assertStatus(423);

    $proof = lifecycleProof($this, $revoke($grant));
    $this->deleteJson($revoke($foreignGrant), headers: ['X-Identity-Confirmation' => $proof])->assertNotFound();
    $different = lifecycleGrant($owner);
    $this->deleteJson($revoke($different), headers: ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    $this->withSession(['impersonated_by' => $protected->id])->deleteJson($revoke($grant), headers: ['X-Identity-Confirmation' => $proof])->assertForbidden();
    session()->forget('impersonated_by');
    session()->save();
    $this->travel(5)->minutes();
    $this->deleteJson($revoke($grant), headers: ['X-Identity-Confirmation' => $proof])->assertStatus(423);
    $this->deleteJson($revoke($grant), headers: ['X-Identity-Confirmation' => lifecycleProof($this, $revoke($grant))])->assertNoContent();
    expect($grant->fresh()->revocation_reason)->toBe('admin_grant')
        ->and($grant->fresh()->revoked_by)->toBe($administrator->id);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
});

it('shows a queued organisation grant revocation without a browser session marker', function (): void {
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    holdTestMcpRevocation($grant, $owner, RevocationReasonEnum::AdminGrant);

    $this->actingAs($administrator)->getJson(route('mcp-oauth.admin.grants.index', ['organisationId' => $administrator->organisation_id]))
        ->assertOk()->assertJsonPath('grants.0.id', $grant->public_id)
        ->assertJsonPath('grants.0.isRevocationPending', true)->assertJsonPath('grants.0.canRevoke', false);
});

it('replaces password confirmation with a user-verified passkey after enrollment', function (): void {
    $owner = User::factory()->create();
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()
        ->withArgs(fn (PublicKeyCredential $assertion, PublicKeyCredentialRequestOptions $options, User $subject): bool => $assertion->rawId === 'test-passkey'
            && $options->userVerification === 'required' && $subject->is($owner))
        ->andReturnUsing(fn () => $owner->passkeys()->sole());
    signInForConfirmation($this, $owner);
    $context = ['context' => $this->postJson('/oauth/authorize', [
        'auth_token' => Str::random(40), 'scopes' => ['projects:write'],
    ])->assertStatus(423)->json('context')];
    $endpoint = route('access.step-up.begin');
    $this->postJson($endpoint, $context + ['can_use_passkey' => true])
        ->assertOk()->assertExactJson(['methods' => ['password']]);

    $passkey = $owner->passkeys()->create(['name' => 'Passkey', 'credential_id' => 'dGVzdC1wYXNza2V5', 'credential' => []]);
    $this->postJson($endpoint, $context + ['can_use_passkey' => true])->assertOk()->assertJsonPath('methods', ['passkey']);
    $start = $this->postJson($endpoint, $context + ['method' => 'passkey'])->assertOk()
        ->assertJsonPath('public_key.userVerification', 'required')->assertJsonCount(1, 'public_key.allowCredentials');
    $this->postJson($endpoint, $context + ['method' => 'password'])->assertForbidden();
    $this->post($endpoint)->assertForbidden();

    $cookie = $start->getCookie(config('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $base64Url = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $start->json('attempt'),
        'assertion' => [
            'id' => $passkey->credential_id,
            'rawId' => $passkey->credential_id,
            'type' => 'public-key',
            'response' => [
                'authenticatorData' => $base64Url(str_repeat("\0", 32)."\x05".str_repeat("\0", 4)),
                'clientDataJSON' => $base64Url(json_encode([
                    'type' => 'webauthn.get', 'challenge' => $start->json('public_key.challenge'),
                    'origin' => 'http://localhost', 'crossOrigin' => false,
                ], JSON_THROW_ON_ERROR)),
                'signature' => $base64Url('fixture'),
            ],
        ],
    ])->assertOk()->assertJsonPath('method', 'passkey')->assertJsonStructure(['proof']);
    $this->postJson(route('access.step-up.verify'), ['attempt' => $start->json('attempt')])->assertUnprocessable();
    $invalid = $this->postJson($endpoint, $context + ['method' => 'passkey'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $invalid, 'assertion' => ['type' => 'public-key']])->assertUnprocessable();
});

it('binds consent continuations and denials to the browser cookie by default', function (string $origin): void {
    config(['app.url' => $origin]);
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Browser test client', 'redirect_uris' => ['https://client.example.com/callback'], 'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
    $authorization = $origin.'/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => 'https://client.example.com/callback',
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(), 'scope' => 'mcp:use projects:read',
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
    ]);
    $first = $this->get($authorization)->assertRedirect();
    $cookieName = '__Host-mcp-oauth-consent';
    $cookie = $first->getCookie($cookieName, false);
    expect($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getDomain())->toBeNull()->and($cookie->getPath())->toBe('/')->and($cookie->getSameSite())->toBe('lax');
    $continuation = $first->headers->get('Location');
    $this->getJson($continuation)->assertForbidden();
    $page = $this->withUnencryptedCookie($cookieName, $cookie->getValue())->get($continuation)->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY');
    $page->assertInertia(fn (AssertableInertia $page) => $page->where('isApprovalStepUpRequired', true));
    $token = session('authToken');
    $this->withUnencryptedCookie($cookieName, 'another-browser')->deleteJson($origin.'/oauth/authorize', ['auth_token' => $token])->assertForbidden();
    $pageCookie = $page->getCookie($cookieName, false);
    $this->withUnencryptedCookie($cookieName, $pageCookie->getValue())->delete($origin.'/oauth/authorize', ['auth_token' => $token])
        ->assertRedirectContains('error=access_denied');
})->with(['HTTPS issuer' => 'https://excubia.example.com', 'loopback issuer' => 'http://localhost']);

it('answers prompt=none locally when the signed-in user has not approved the client', function (): void {
    $this->actingAs(User::factory()->create());
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Silent client', 'redirect_uris' => ['https://client.example.com/callback'], 'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    $this->getJson('/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => 'https://client.example.com/callback',
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(), 'scope' => 'mcp:use projects:read',
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'prompt' => 'none',
    ]))->assertBadRequest()->assertHeaderMissing('Location')->assertJsonPath('error', 'interaction_required');
});
