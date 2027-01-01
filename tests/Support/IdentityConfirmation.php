<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Models\ApiKey;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Tests\TestCase;

/** @return array{key: ApiKey, grant: ApiKey, otherKey: ApiKey} */
function recoveryCredentials(User $user): array
{
    $credential = fn (User $owner, CredentialKindEnum $kind): ApiKey => ApiKey::factory()->create([
        'owner_id' => $owner->id,
        'organisation_id' => $owner->organisation_id,
        'credential_kind' => $kind->value,
        'oauth_client_id' => $kind === CredentialKindEnum::OauthGrant ? (string) Str::uuid() : null,
    ]);

    return [
        'key' => $credential($user, CredentialKindEnum::ApiKey),
        'grant' => $credential($user, CredentialKindEnum::OauthGrant),
        'otherKey' => $credential(User::factory()->create(), CredentialKindEnum::ApiKey),
    ];
}

/** Creates the same session and revocation registry entries as a real browser sign-in. */
function signInForConfirmation(TestCase $test, User $user, ?BrowserSession $session = null): void
{
    $session ??= app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
    $test->actingAs($user, 'web')->withSession([
        Auth::guard('web')->getName() => $user->id,
        BrowserSession::SESSION_KEY => $session->public_id,
    ])->withCredentials()->withCookie(config()->string('session.cookie'), app('session.store')->getId());
}

function useRecoveryBrowserCookie(TestCase $test, TestResponse $response): void
{
    $cookie = $response->getCookie(config()->string('session.cookie'), false);
    if ($cookie !== null) {
        $test->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

/** @return list<string> */
function signInWithSavedCode(TestCase $test, User $user): array
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    app(GenerateNewRecoveryCodes::class)($user);
    $codes = array_values($user->recoveryCodes());
    $login = $test->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => true]);
    useRecoveryBrowserCookie($test, $login->assertRedirect(route('two-factor.login')));
    $recovery = $test->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]]);
    useRecoveryBrowserCookie($test, $recovery->assertRedirect(route('identity-confirmation.recover-passkey', absolute: false)));
    $recovery->assertCookieMissing(auth()->guard('web')->getRecallerName());
    $test->assertAuthenticatedAs($user);

    return $codes;
}

/** @param array<string, mixed> $credentials */
function identityProof(TestCase $test, string $context, string $method = 'password', array $credentials = ['password' => 'password']): array
{
    $attempt = $test->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => $method])
        ->assertOk()->json('attempt');

    return $test->postJson(route('access.step-up.verify'), ['attempt' => $attempt, ...$credentials])->assertOk()->json();
}

/**
 * Plays the challenge, verification and retry using an independently signed-in browser.
 *
 * @param  array<string, string>  $cookies
 * @param  array<string, mixed>  $draft
 */
function confirmWithBrowserCookies(TestCase $test, array $cookies, string $method, string $url, array $draft = []): TestResponse
{
    $challenged = $test->call($method, $url, $draft, $cookies);
    expect($challenged->baseResponse->getStatusCode())->toBe(423, 'Expected a confirmation challenge. Redirect: '.$challenged->headers->get('Location'));
    $context = $challenged->json('context');
    $json = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    $begin = $test->call('POST', route('access.step-up.begin'), cookies: $cookies, server: $json, content: json_encode([
        'context' => $context, 'method' => 'password',
    ], JSON_THROW_ON_ERROR));
    $start = $begin->assertOk()->json('attempt');
    $proof = $test->call('POST', route('access.step-up.verify'), cookies: $cookies, server: $json, content: json_encode([
        'attempt' => $start, 'password' => 'password',
    ], JSON_THROW_ON_ERROR))->assertOk()->json('proof');

    return $test->call($method, $url, $draft, $cookies, server: ['HTTP_X_IDENTITY_CONFIRMATION' => $proof]);
}
