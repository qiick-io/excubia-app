<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Creates the same session and revocation registry entries as a real browser sign-in. */
function signInForConfirmation(TestCase $test, User $user, ?BrowserSession $session = null): void
{
    $session ??= app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
    $test->actingAs($user, 'web')->withSession([
        Auth::guard('web')->getName() => $user->id,
        BrowserSession::SESSION_KEY => $session->public_id,
    ])->withCredentials()->withCookie(config()->string('session.cookie'), app('session.store')->getId());
}

/** @param array<string, mixed> $credentials */
function identityProof(TestCase $test, string $context, string $method = 'password', array $credentials = ['password' => 'password']): array
{
    $attempt = $test->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => $method])
        ->assertOk()->json('attempt');

    return $test->postJson(route('access.step-up.verify'), ['attempt' => $attempt, ...$credentials])->assertOk()->json();
}

/** @param array<string, mixed> $draft */
function confirmIdentityRequest(TestCase $test, string $method, string $url, array $draft = [], ?string $typedName = null): TestResponse
{
    $context = $test->json($method, $url, $draft)->assertStatus(423)->json('context');
    $credentials = ['password' => 'password', ...($typedName === null ? [] : ['typed_name' => $typedName])];
    $proof = identityProof($test, $context, credentials: $credentials)['proof'];

    return $test->call($method, $url, [...$draft, ...($typedName === null ? [] : ['typed_name' => $typedName])], server: [
        'HTTP_'.str_replace('-', '_', strtoupper(RequireIdentityConfirmationMiddleware::PROOF)) => $proof,
    ]);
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
