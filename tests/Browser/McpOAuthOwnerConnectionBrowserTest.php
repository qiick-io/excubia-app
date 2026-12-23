<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use League\OAuth2\Server\AuthorizationServer;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentFetcherContract;
use Qiick\McpOAuth\Data\ClientMetadataDocumentData;
use Qiick\McpOAuth\Enums\ClientMetadataFetchStatusEnum;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * Restoring a seeded credential installs Playwright's virtual authenticator.
 * The unrelated relying party leaves the test owner to register a new passkey.
 *
 * @return array{cookies: array{}, origins: array{}, credentials: list<array{rpId: string, id: string, userHandle: string, privateKey: string, publicKey: string, signCount: int}>}
 */
function consentPasskeyStorageState(): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    expect(openssl_pkey_export($key, $privateKey))->toBeTrue();
    $keyDetails = openssl_pkey_get_details($key);
    expect($keyDetails)->toBeArray();
    $encodeKey = fn (string $pem): string => strtr(rtrim(preg_replace('/-----[A-Z ]+-----|\s/', '', $pem), '='), '+/', '-_');

    return [
        'cookies' => [],
        'origins' => [],
        'credentials' => [[
            'rpId' => 'unused.example.test',
            'id' => str_repeat('A', 22),
            'userHandle' => str_repeat('A', 22),
            'privateKey' => $encodeKey($privateKey),
            'publicKey' => $encodeKey($keyDetails['key']),
            'signCount' => 0,
        ]],
    ];
}

it('exchanges the code issued to a fresh owner after browser consent', function (bool $hasPasskey): void {
    // audit:check requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
    // RefreshDatabase already ran migrate:fresh. This child only clears configuration.
    Process::fake();
    $this->artisan('excubia:upgrade', ['--force' => true])->assertSuccessful();
    expect(Artisan::call('excubia:setup-link'))->toBe(0);
    expect(preg_match('/#token=([^\s]+)/', Artisan::output(), $setupLink))->toBe(1);

    $page = visit('/setup', $hasPasskey ? ['storageState' => consentPasskeyStorageState()] : [])->withHost('localhost');
    $page = $hasPasskey ? $page->inDarkMode() : $page->inLightMode();
    $password = 'Local-owner-Passphrase42!';
    $page->script('window.location.hash = '.json_encode('token='.$setupLink[1], JSON_THROW_ON_ERROR));
    $page->waitForText('Organisation name (optional)')
        ->fill('first_name', 'Test')
        ->fill('email', 'owner@example.test')
        ->fill('password', $password)
        ->fill('password_confirmation', $password)
        ->press('Create organisation and owner')
        ->assertPathIs(route('dashboard', absolute: false));

    $origin = $page->script('() => location.origin');
    if ($hasPasskey) {
        config(['passkeys.relying_party_id' => 'localhost', 'passkeys.allowed_origins' => [$origin]]);
        $page->page()->goto($origin.'/settings/security');
        confirmBrowserIdentity($page, isDialog: false, value: $password)
            ->fill('[data-test="passkey-name-input"]', 'Consent test passkey')
            ->click('[data-test="add-passkey-button"]');
        confirmBrowserIdentity($page, value: $password)->waitForText('Consent test passkey');
    }

    expect(User::query()->sole()->passkeys()->exists())->toBe($hasPasskey);
    config(['mcp-oauth.bind_consent_to_browser' => true]);
    $callbackPath = '/test-oauth-client/callback';
    Route::get($callbackPath, fn () => response('OAuth client callback'));
    $callback = str_replace('localhost', '127.0.0.1', $origin).$callbackPath;
    $client = 'https://claude.ai/oauth/claude-code-client-metadata';
    $this->mock(ClientMetadataDocumentFetcherContract::class)->shouldReceive('fetch')->with($client, null)->once()
        ->andReturn(new ClientMetadataDocumentData(
            ClientMetadataFetchStatusEnum::Fetched,
            ['client_id' => $client, 'client_name' => 'Claude Code', 'redirect_uris' => ['http://127.0.0.1'.$callbackPath]],
            maxAgeSeconds: 300,
        ));
    $resource = $origin.'/mcp';
    $verifier = str_repeat('v', 64);
    $page->page()->goto($origin.'/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => $resource,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
        'state' => 'consent-browser-state',
    ]));
    $page->waitForText('Claude Code')->assertQueryStringHas('mcp_consent')
        ->press('Connect')->waitForText('Confirm it’s you')->assertPathIs('/oauth/authorize');

    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
    if ($hasPasskey) {
        $page->click('[role="alertdialog"] button[type="submit"]');
    } else {
        confirmBrowserIdentity($page, value: $password);
    }

    $page->assertPathIs($callbackPath)->assertQueryStringHas('state', 'consent-browser-state')
        ->assertQueryStringHas('iss', $origin)->assertQueryStringMissing('error')->assertQueryStringHas('code');
    $code = $page->script('() => new URLSearchParams(location.search).get("code")');
    // Pest recycles the browser container. Rebuild Passport's server with the token request's scoped repositories.
    app()->forgetInstance(AuthorizationServer::class);
    config(['app.url' => $origin]);
    $exchange = [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => $resource,
        'code' => $code,
        'code_verifier' => $verifier,
    ];
    $token = $this->post($origin.'/oauth/token', $exchange, ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('scope', 'mcp:use');
    $version = '2026-07-28';
    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => $version,
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'consent-browser-test', 'version' => '1.0.0'],
        ]],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$token->json('access_token'),
        'MCP-Protocol-Version' => $version,
        'Mcp-Method' => 'tools/list',
    ])->assertOk()->assertJsonStructure(['result' => ['tools']]);
    $this->post($origin.'/oauth/token', $exchange, ['Accept' => 'application/json'])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
})->with(['password-only owner' => false, 'owner with a passkey' => true]);
