<?php

declare(strict_types=1);

use App\Actions\RevokeAccountMcpOAuthGrantsAction;
use App\Enums\RoleEnum;
use App\Jobs\RetryMcpOAuthGrantRevocationJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Mcp\McpOAuthAuditService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Events\McpRefreshTokenReusedEvent;
use Qiick\McpOAuth\McpOAuthServer;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

beforeEach(function (): void {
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

function lifecycleTotp(User $user): void
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('test-secret'),
        'two_factor_confirmed_at' => now(),
    ])->save();
}

function lifecycleProof(string $target): string
{
    $context = ['purpose' => 'mcp-oauth.admin-revoke', 'target' => $target];
    $start = test()->postJson(route('connected-apps.confirm'), $context + ['method' => 'password_and_totp'])->assertOk();
    $cookie = $start->getCookie(config('session.cookie'), false);
    test()->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    return test()->postJson(route('connected-apps.confirm'), $context + ['attempt' => $start->json('attempt'), 'password' => 'password', 'code' => '123456'])
        ->assertOk()->json('proof');
}

it('keeps a held personal revoke pending until it appears in the 30 day history', function (): void {
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    $other = lifecycleGrant(User::factory()->create(), ['revoked_at' => now()]);
    $old = lifecycleGrant($owner, ['revoked_at' => now()->subDays(30)->subSecond()]);
    lifecycleTokens($grant);
    DB::table('oauth_pending_revocations')->insert([
        'id' => (string) Str::uuid(), 'grant_id' => $grant->public_id, 'client_id' => $grant->oauth_client_id,
        'user_identifier' => (string) $owner->id, 'reason' => 'user', 'leased_until' => now()->addMinute(), 'created_at' => now(),
    ]);

    $this->actingAs($owner)->deleteJson(route('connected-apps.destroy', $grant->public_id))->assertConflict();
    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $this->get(route('connected-apps.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connectedApps.0.id', $grant->public_id)->where('pendingRevocations', [$grant->public_id])->has('revokedApps', 0));

    $this->travel(2)->minutes();
    $this->artisan('mcp-oauth:complete-revocations')->assertSuccessful();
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
    lifecycleTokens($grant);
    lifecycleTokens($crossOrganisation);
    lifecycleTotp($owner);

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    match ($operation) {
        'sign out' => $this->delete(route('browser-sessions.destroy'))->assertRedirect(route('login')),
        'disable factor' => $this->delete(route('two-factor.disable'))->assertRedirect(),
        'reset factor' => $this->post(route('two-factor.enable'), ['force' => true])->assertRedirect(),
        'admin revoke' => $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Admin->value))
            ->post(route('users.revoke-browser-sessions', $owner))->assertRedirect(),
    };

    foreach ([$grant, $crossOrganisation] as $affected) {
        expect($affected->fresh()->revocation_reason)->toBe($reason);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $affected->public_id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $affected->public_id, 'revoked' => true]);
    }
    expect($other->fresh()->revoked_at)->toBeNull()->and($personal->fresh()->revoked_at)->toBeNull();
    if ($operation === 'disable factor' || $operation === 'reset factor') {
        $entry = Activity::query()->where('event', 'two_factor_changed')->sole();
        expect($entry->causer?->is($owner))->toBeTrue()
            ->and($entry->subject?->is($owner))->toBeTrue()
            ->and($entry->properties->get('reason'))->toBe($reason);
    }
})->with([
    'global sign-out' => ['sign out', 'signed_out_everywhere'],
    'factor disable' => ['disable factor', 'two_factor_disabled'],
    'factor reset' => ['reset factor', 'two_factor_reset'],
    'administrator revocation' => ['admin revoke', 'sessions_revoked'],
]);

it('records refresh reuse with the public grant and affected token count', function (): void {
    $client = (string) Str::uuid();
    $grant = (string) Str::uuid();
    event(new McpRefreshTokenReusedEvent($client, 'pseudonymous-subject', $grant, 2));

    $entry = Activity::query()->where('event', 'oauth_refresh_token_reused')->sole();
    expect($entry->properties->all())->toBe(['client_id' => $client, 'revoked_token_count' => 2, 'grant_id' => $grant, 'actor_kind' => 'unattended'])
        ->and($entry->causer_id)->toBeNull();
});

it('retries the failed grant without revoking a connection authorized after the account change', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $grant = lifecycleGrant($owner);
    lifecycleTokens($grant);
    $this->mock(AuditLoggerContract::class)->shouldReceive('record')->once()->andThrow(new RuntimeException('Audit storage unavailable'));

    expect(app(RevokeAccountMcpOAuthGrantsAction::class)->execute($owner, RevocationReasonEnum::SignedOutEverywhere))->toBeFalse()
        ->and($grant->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
    $retry = Queue::pushed(RetryMcpOAuthGrantRevocationJob::class)->sole();
    expect($retry->grantId)->toBe($grant->public_id);
    $later = lifecycleGrant($owner);
    app()->bind(AuditLoggerContract::class, McpOAuthAuditService::class);
    app()->call([$retry, 'handle']);

    expect($grant->fresh()->revocation_reason)->toBe('signed_out_everywhere')
        ->and($later->fresh()->revoked_at)->toBeNull();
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
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('test-secret', '123456')->andReturnTrue();

    $organisation = $administrator->organisation_id;
    $overview = route('mcp-oauth.admin.grants.index', ['organisationId' => $organisation]);
    $revoke = fn (ApiKey $target): string => route('mcp-oauth.admin.grants.destroy', [$organisation, $target->public_id]);
    $this->actingAs($owner)->getJson($overview)->assertForbidden();
    $this->actingAs($administrator)->getJson($overview)->assertOk()
        ->assertJsonPath('counts', ['active' => 2, 'revoked' => 1])->assertJsonCount(3, 'grants');
    $this->getJson($overview.'?status=active')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'grants');
    $this->getJson($overview.'?'.http_build_query(['status' => 'revoked', 'user' => $owner->public_id, 'client' => $grant->oauth_client_id]))
        ->assertOk()->assertJsonCount(1, 'grants')->assertJsonPath('grants.0.id', $sibling->public_id)
        ->assertJsonPath('grants.0.userId', $owner->public_id)->assertJsonPath('grants.0.revocationReason', 'security')
        ->assertJsonPath('total', 1)->assertJsonPath('counts', ['active' => 1, 'revoked' => 1]);
    $this->getJson(route('mcp-oauth.admin.grants.index', ['organisationId' => $foreign->id]))->assertForbidden();
    $this->deleteJson($revoke($foreignGrant))->assertNotFound();
    $this->deleteJson($revoke($protectedGrant))->assertForbidden();
    $this->withSession(['auth.password_confirmed_at' => now()->unix()])->deleteJson($revoke($grant))->assertStatus(423);

    $proof = lifecycleProof($organisation.'/'.$grant->public_id);
    $different = lifecycleGrant($owner);
    $this->deleteJson($revoke($different), headers: ['X-OAuth-Step-Up' => $proof])->assertStatus(423);
    $this->withSession(['impersonated_by' => $protected->id])->deleteJson($revoke($grant), headers: ['X-OAuth-Step-Up' => $proof])->assertForbidden();
    session()->forget('impersonated_by');
    session()->save();
    $this->travel(5)->minutes();
    $this->deleteJson($revoke($grant), headers: ['X-OAuth-Step-Up' => $proof])->assertStatus(423);
    $this->deleteJson($revoke($grant), headers: ['X-OAuth-Step-Up' => lifecycleProof($organisation.'/'.$grant->public_id)])->assertNoContent();
    expect($grant->fresh()->revocation_reason)->toBe('admin_grant');
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $grant->public_id, 'revoked' => true]);
});

it('offers only enrolled strong confirmation methods and requests passkey user verification', function (): void {
    $owner = User::factory()->create();
    $context = ['purpose' => 'mcp-oauth.approve', 'target' => Str::random(40)];
    $endpoint = route('connected-apps.confirm');
    $this->actingAs($owner)->withSession(['authToken' => $context['target']])
        ->postJson($endpoint, $context + ['can_use_passkey' => true])->assertOk()->assertJsonPath('methods', []);

    $passkey = $owner->passkeys()->create(['name' => 'Passkey', 'credential_id' => 'dGVzdC1wYXNza2V5', 'credential' => []]);
    $this->postJson($endpoint, $context + ['can_use_passkey' => true])->assertOk()->assertJsonPath('methods', ['passkey']);
    $start = $this->postJson($endpoint, $context + ['method' => 'passkey'])->assertOk()
        ->assertJsonPath('public_key.userVerification', 'required')->assertJsonCount(1, 'public_key.allowCredentials');
    $this->postJson($endpoint, $context + ['method' => 'password'])->assertUnprocessable();
    $this->post($endpoint)->assertForbidden();

    $cookie = $start->getCookie(config('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $base64Url = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()
        ->withArgs(fn (PublicKeyCredential $assertion, PublicKeyCredentialRequestOptions $options, User $subject): bool => $assertion->rawId === 'test-passkey'
            && $options->userVerification === 'required' && $subject->is($owner))
        ->andReturn($passkey);
    $this->postJson($endpoint, $context + [
        'attempt' => $start->json('attempt'),
        'assertion' => [
            'id' => $passkey->credential_id,
            'rawId' => $passkey->credential_id,
            'type' => 'public-key',
            'response' => [
                'authenticatorData' => $base64Url(str_repeat("\0", 37)),
                'clientDataJSON' => $base64Url(json_encode([
                    'type' => 'webauthn.get', 'challenge' => $start->json('public_key.challenge'),
                    'origin' => 'http://localhost', 'crossOrigin' => false,
                ], JSON_THROW_ON_ERROR)),
                'signature' => $base64Url('fixture'),
            ],
        ],
    ])->assertOk()->assertJsonPath('method', 'passkey')->assertJsonStructure(['proof']);
    $this->postJson($endpoint, $context + ['attempt' => $start->json('attempt')])->assertStatus(423);
    $invalid = $this->postJson($endpoint, $context + ['method' => 'passkey'])->assertOk()->json('attempt');
    $this->postJson($endpoint, $context + ['attempt' => $invalid, 'assertion' => ['type' => 'public-key']])->assertUnprocessable();
});

it('binds an HTTPS consent continuation and denial to the browser cookie', function (): void {
    config(['app.url' => 'https://excubia.example.com', 'mcp-oauth.bind_consent_to_browser' => true]);
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Browser test client', 'redirect_uris' => ['https://client.example.com/callback'], 'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');
    $origin = 'https://excubia.example.com';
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
});
