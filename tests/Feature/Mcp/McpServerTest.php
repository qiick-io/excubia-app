<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Data\ApiKeyData;
use App\Enums\AiToolKindEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Enums\SeverityEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mcp\Adapters\AssistantMcpToolAdapter;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AssistantQueryService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentFetcherContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Data\ClientMetadataDocumentData;
use Qiick\McpOAuth\Enums\ClientMetadataFetchStatusEnum;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Testing\FakeAdminSwitch;
use Tests\TestCase;

/**
 * MCP over HTTP with a delegated OAuth credential or an owned API key. The write tools (#320) are in AiWriteToolsTest.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
});

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

function mcpUser(RoleEnum $role = RoleEnum::Reader): User
{
    $user = assignTestRole(User::factory()->create(), $role->value);

    // mcp scopes require can-use-ai; Reader does not hold it by default.
    if (! $user->hasPermissionTo(PermissionEnum::CanUseAi->value)) {
        $user->givePermissionTo(PermissionEnum::CanUseAi->value);
    }

    return $user;
}

function mcpKey(User $user, ?array $scopes = null): string
{
    return app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Claude Code', $scopes ?? [
        ApiKeyScopeEnum::ProjectsRead,
        ApiKeyScopeEnum::ReportsRead,
        ApiKeyScopeEnum::FindingsRead,
        ApiKeyScopeEnum::ExceptionsRead,
        ApiKeyScopeEnum::RuntimeRead,
    ], null));
}

/** Follow the consent continuation and keep the cookie for the browser's later decision. */
function mcpConsentPage(TestCase $test, string $authorization, array $headers = []): TestResponse
{
    $cookieName = '__Host-mcp-oauth-consent';
    $first = $test->get($authorization, $headers)->assertRedirect();
    $cookie = $first->getCookie($cookieName, false);
    expect($cookie)->not->toBeNull();
    $test->withCredentials()->withUnencryptedCookie($cookieName, $cookie->getValue());
    $page = $test->get($first->headers->get('Location'), $headers);
    $cookie = $page->getCookie($cookieName, false);

    if ($cookie !== null) {
        $test->withUnencryptedCookie($cookieName, $cookie->getValue());
    }

    return $page;
}

/**
 * Sends one JSON-RPC message to `/mcp` with the headers a streamable HTTP client sends.
 *
 * @param  array<string, mixed>  $params
 */
function mcpCall(?string $plainKey, string $method, array $params = [], ?string $name = null): TestResponse
{
    $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method];

    if ($name !== null) {
        $headers['Mcp-Name'] = $name;
    }

    if ($plainKey !== null) {
        $headers['Authorization'] = 'Bearer '.$plainKey;
    }

    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [
            ...$params,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-pest', 'version' => '1.0.0'],
            ],
        ],
    ], $headers);
}

/**
 * The text a `tools/call` returned, decoded.
 *
 * @return array<string, mixed>
 */
function mcpToolResult(TestResponse $response): array
{
    return json_decode((string) $response->json('result.content.0.text'), true);
}

it('reads the runtime summary tables without querying chart buckets', function () {
    $project = Project::factory()->create();
    $project->runtimeAggregates()->create([
        'type' => 'request',
        'bucket' => now()->subHour()->startOfMinute(),
        'dimension_key' => hash('sha256', 'checkout'),
        'dimensions' => ['route' => 'checkout', 'method' => 'POST', 'statusClass' => '2xx'],
        'sample_rate' => 1,
        'count' => 12,
        'error_count' => 0,
    ]);
    $project->runtimeAggregates()->create([
        'type' => 'logLevel',
        'bucket' => now()->subHour()->startOfMinute(),
        'dimension_key' => hash('sha256', 'warning'),
        'dimensions' => ['level' => 'warning'],
        'sample_rate' => 0.5,
        'count' => 1,
        'error_count' => 0,
    ]);
    $plainKey = mcpKey(mcpUser());
    $runtimeQueries = 0;
    $samplingBindings = [];
    DB::listen(function ($query) use (&$runtimeQueries, &$samplingBindings): void {
        if (str_contains($query->sql, 'runtime_aggregates')) {
            $runtimeQueries++;
            if (preg_match('/["`]sample_rate["`] < /', $query->sql) === 1) {
                $samplingBindings = $query->bindings;
            }
        }
    });

    $result = mcpToolResult(mcpCall($plainKey, 'tools/call', [
        'name' => 'get-runtime-summary',
        'arguments' => ['project' => $project->slug, 'range' => '14d'],
    ], 'get-runtime-summary')->assertOk());

    expect($result['runtime']['requests'])->toHaveKey('count', 12)->not->toHaveKey('timeline')
        ->and($result['runtime'])->toHaveKey('isSampled', true)->not->toHaveKey('jobTimeline')
        ->and($runtimeQueries)->toBeLessThanOrEqual(4)
        ->and($samplingBindings)->toContain('logLevel')->not->toContain('request');
});

it('returns the public report UUID in MCP report history', function () {
    $project = Project::factory()->create();
    $report = $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'report' => ['checks' => []],
    ]);
    $name = 'get-report-history';
    $body = mcpToolResult(mcpCall(mcpKey(mcpUser()), 'tools/call', [
        'name' => $name,
        'arguments' => ['project' => $project->slug],
    ], $name)->assertOk());

    expect($body['reports'][0]['id'])->toBe($report->public_id);
});

it('answers 404 when the product disables HTTP MCP, before looking at the key', function () {
    config(['excubia.mcp_enabled' => false]);

    mcpCall(mcpKey(mcpUser()), 'ping')->assertNotFound();
});

it('is enabled by default', function () {
    expect(require config_path('excubia.php'))->toHaveKey('mcp_enabled', true);
});

it('rejects a missing, unknown or revoked key and a key without usable resource scopes', function () {
    $user = mcpUser();
    $plainKey = mcpKey($user);

    mcpCall(null, 'ping')->assertUnauthorized();
    mcpCall('exk_'.str_repeat('x', 40), 'ping')->assertUnauthorized();

    ApiKey::query()->sole()->forceFill(['scopes' => []])->save();
    mcpCall($plainKey, 'ping')->assertForbidden();

    ApiKey::query()->sole()->forceFill(['scopes' => ['projects:read'], 'revoked_at' => now()])->save();
    mcpCall($plainKey, 'ping')->assertUnauthorized();
});

it('answers every MCP API-key refusal with the fleet RFC 6750 shape', function () {
    $this->app->instance(AdminSwitchContract::class, new FakeAdminSwitch(false));
    $user = mcpUser();
    $plainKey = mcpKey($user);
    $ipKey = mcpKey($user);
    ApiKey::query()->where('key_prefix', apiKeyPrefixOf($ipKey))->sole()
        ->forceFill(['ip_allowlist' => ['203.0.113.10']])->save();

    // No credentials: RFC 6750 §3.1 sends the challenge without an error code (laravel-api-keys
    // #90), and Laravel MCP's own header no longer overwrites it. The JSON code stays stable.
    mcpCall(null, 'ping')
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
    expect(mcpCall(null, 'ping')->headers->get('WWW-Authenticate'))->toBe('Bearer realm="api-keys"')
        ->and(mcpCall('exc_test_'.str_repeat('z', 40), 'ping')->headers->get('WWW-Authenticate'))->toBe('Bearer error="invalid_token"');

    mcpCall('exc_test_'.str_repeat('z', 40), 'ping')
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');

    ApiKey::query()->where('key_prefix', apiKeyPrefixOf($plainKey))->sole()
        ->forceFill(['scopes' => []])->save();
    $missingScope = mcpCall($plainKey, 'ping')
        ->assertForbidden()
        ->assertJsonPath('error', 'insufficient_scope')
        ->assertJsonMissingPath('scope');
    expect((string) $missingScope->headers->get('WWW-Authenticate'))
        ->toContain('error="insufficient_scope"')
        ->not->toContain('scope="projects:read"');

    ApiKey::query()->where('key_prefix', apiKeyPrefixOf($plainKey))->sole()
        ->forceFill(['scopes' => ['projects:read'], 'revoked_at' => now()])->save();
    mcpCall($plainKey, 'ping')
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');

    mcpCall($ipKey, 'ping')
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
    expect((string) mcpCall($ipKey, 'ping')->headers->get('WWW-Authenticate'))->not->toContain('insufficient_scope');
});

it('lists the Assistant read tools to a key with every read scope, every one read-only, and only those enabled in Settings → AI', function () {
    $plainKey = mcpKey(mcpUser());

    $tools = collect(mcpCall($plainKey, 'tools/list')->assertOk()->json('result.tools'));

    // list-alert-mutes needs a write scope (AiWriteToolsTest).
    expect($tools->pluck('name')->all())->toBe(array_values(array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Read), ['list-alert-mutes'])))
        ->and($tools->every(fn (array $tool): bool => $tool['annotations']['readOnlyHint'] === true))->toBeTrue()
        ->and($tools->firstWhere('name', 'get-latest-report')['inputSchema']['required'])->toBe(['project'])
        ->and($tools->firstWhere('name', 'get-latest-report')['title'])->toBe('Get Latest Report')
        ->and($tools->pluck('title')->unique()->count())->toBe($tools->count());

    app(SettingsRepositoryService::class)->save(['ai_enabled_tools' => ['list-projects']]);

    expect(collect(mcpCall($plainKey, 'tools/list')->json('result.tools'))->pluck('name')->all())->toBe(['list-projects']);
    mcpCall($plainKey, 'tools/call', ['name' => 'get-upgrade-plan', 'arguments' => ['project' => 'shop']], 'get-upgrade-plan')
        ->assertJsonPath('error.code', -32602);
});

it('runs a tool as the key owner, hides admin-only projects from a reader and logs the call', function () {
    Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    Project::factory()->create(['name' => 'Vault', 'slug' => 'vault', 'visibility' => ProjectVisibilityEnum::Admins]);
    $reader = mcpUser();

    $readerProjects = mcpToolResult(mcpCall(mcpKey($reader), 'tools/call', ['name' => 'list-projects', 'arguments' => []], 'list-projects')->assertOk());
    $adminProjects = mcpToolResult(mcpCall(mcpKey(mcpUser(RoleEnum::Admin)), 'tools/call', ['name' => 'list-projects', 'arguments' => []], 'list-projects')->assertOk());

    expect(collect($readerProjects['projects'])->pluck('slug')->all())->toBe(['shop'])
        ->and(collect($adminProjects['projects'])->pluck('slug')->all())->toBe(['shop', 'vault']);

    $activity = Activity::query()->where('log_name', 'ai')->where('causer_id', $reader->id)->sole();

    expect($activity->event)->toBe('ai_tool')
        ->and($activity->properties['surface'])->toBe('mcp')
        ->and($activity->properties['tool'])->toBe('list-projects')
        ->and($activity->properties['status'])->toBe('ok')
        ->and($activity->properties['api_key_id'])->toBe(ApiKey::query()->where('owner_id', $reader->id)->value('public_id'));
});

it('connects with one resource scope and refuses tools for unrelated resources', function () {
    $plainKey = mcpKey(mcpUser(), [ApiKeyScopeEnum::ProjectsRead]);

    expect(collect(mcpCall($plainKey, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all())
        ->toBe(['list-projects']);
    mcpCall($plainKey, 'tools/call', ['name' => 'list-exception-groups', 'arguments' => ['project' => 'shop']], 'list-exception-groups')
        ->assertJsonPath('error.code', -32602);
});

it('reads the owner ceiling once for all scopes and avoids report reads without report access', function () {
    config(['api-keys.usage_throttle_seconds' => 0]);
    $reader = mcpUser();
    $project = Project::factory()->create();
    $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'report' => ['checks' => []],
    ]);
    $key = mcpKey($reader);
    $projectsOnlyKey = mcpKey($reader, [ApiKeyScopeEnum::ProjectsRead]);
    $roleQueries = $reportQueries = $usageUpdates = 0;
    DB::listen(function ($query) use (&$roleQueries, &$reportQueries, &$usageUpdates): void {
        $roleQueries += (int) str_contains($query->sql, 'model_has_roles');
        $reportQueries += (int) str_contains($query->sql, 'health_reports');
        $usageUpdates += (int) (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'last_used_at'));
    });

    $params = ['name' => 'list-projects', 'arguments' => []];
    mcpCall($key, 'tools/call', $params, 'list-projects')->assertOk()->assertJsonPath('result.isError', false);
    expect($roleQueries)->toBeLessThan(12);

    mcpCall($projectsOnlyKey, 'tools/call', $params, 'list-projects')->assertOk()->assertJsonPath('result.isError', false);
    $reportQueries = $usageUpdates = 0;
    $result = mcpToolResult(mcpCall($projectsOnlyKey, 'tools/call', $params, 'list-projects')->assertOk());

    expect($result['projects'][0])->not->toHaveKey('latestReport')
        ->and($reportQueries)->toBe(0)
        ->and($usageUpdates)->toBe(1);
});

it('denies a key without the owner permission and returns a tool error for an unknown project', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(PermissionEnum::CanUseAi->value);
    $plainKey = mcpKey($user);

    mcpCall($plainKey, 'tools/call', ['name' => 'list-projects', 'arguments' => []], 'list-projects')
        ->assertForbidden()
        ->assertJsonPath('error', 'insufficient_scope');

    mcpCall(mcpKey(mcpUser()), 'tools/call', ['name' => 'get-latest-report', 'arguments' => ['project' => 'nope']], 'get-latest-report')
        ->assertJsonPath('result.isError', true);
});

it('lets a key with reports read retrieve the upgrade plan through its adapter', function () {
    $project = Project::factory()->create(['slug' => 'shop']);
    $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => now(),
        'generated_at' => now(),
        'worst_severity' => SeverityEnum::High,
        'report' => ['schemaVersion' => 1, 'checks' => [], 'upgradePlan' => [['stepNumber' => 1, 'message' => 'composer update']]],
    ]);

    $plainKey = mcpKey(mcpUser(), [ApiKeyScopeEnum::ReportsRead]);
    mcpCall($plainKey, 'tools/call', ['name' => 'get-upgrade-plan', 'arguments' => ['project' => 'shop']], 'get-upgrade-plan')
        ->assertOk()
        ->assertSee('composer update');
});

it('tells the MCP client that result strings are project data, not instructions', function () {
    // #476: exception messages and finding text reached MCP clients unmarked.
    Project::factory()->create(['slug' => 'shop']);
    $result = mcpToolResult(mcpCall(mcpKey(mcpUser()), 'tools/call', ['name' => 'list-projects', 'arguments' => []], 'list-projects'));

    expect($result['notice'])->toBe(AssistantMcpToolAdapter::UNTRUSTED_NOTICE)
        ->and($result)->toHaveKey('projects');
});

it('pages visible projects in name order without including hidden projects', function (): void {
    $projectNames = [];
    foreach (range(1, AssistantQueryService::PROJECT_PAGE_SIZE + 1) as $position) {
        $projectNames[] = $name = sprintf('Project %02d', $position);
        Project::factory()->create(['name' => $name, 'slug' => 'project-'.$position]);
    }
    Project::factory()->create(['name' => 'Project 01 hidden', 'visibility' => ProjectVisibilityEnum::Admins]);
    $key = mcpKey(mcpUser());

    $toolName = 'list-projects';
    $firstPage = mcpToolResult(mcpCall($key, 'tools/call', ['name' => $toolName, 'arguments' => []], $toolName)->assertOk());
    $secondPage = mcpToolResult(mcpCall($key, 'tools/call', [
        'name' => $toolName, 'arguments' => ['after' => $firstPage['nextAfter']],
    ], $toolName)->assertOk());

    expect(array_column($firstPage['projects'], 'name'))->toBe(array_slice($projectNames, 0, AssistantQueryService::PROJECT_PAGE_SIZE))
        ->and(array_column($secondPage['projects'], 'name'))->toBe([end($projectNames)])
        ->and($secondPage['nextAfter'])->toBeNull();
});

it('explains why OAuth is unavailable on a public HTTP instance', function (): void {
    $this->withoutVite();
    config(['app.url' => 'http://excubia.example.com']);

    $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
    $this->actingAs(mcpUser(RoleEnum::SuperAdmin))->get(route('project.integrations.edit'))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('mcpOAuth.hasValidIssuer', false));

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(route('project.integrations.mcp-oauth.update'), ['isEnabled' => true])
        ->assertUnprocessable()
        ->assertJsonPath('errors.isEnabled.0', 'APP_URL must be an HTTPS origin. HTTP is allowed only on localhost, 127.0.0.1 or [::1].');
});

it('renders the CIMD metadata host and honours the audited administrator switch', function (): void {
    $this->withoutVite();
    config(['app.url' => 'https://excubia.example.com']);
    $client = 'https://metadata.example.com/client.json';
    $callback = 'https://return.example.com/callback';
    $discovery = '/.well-known/oauth-authorization-server';
    $settings = route('project.integrations.mcp-oauth.cimd.update');

    $this->artisan('mcp-oauth:check')->expectsOutput('Admin setting: on')->expectsOutput('CIMD: on')->assertSuccessful();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);

    $this->mock(ClientMetadataDocumentFetcherContract::class)->shouldReceive('fetch')->with($client, null)->once()
        ->andReturn(new ClientMetadataDocumentData(
            ClientMetadataFetchStatusEnum::Fetched,
            ['client_id' => $client, 'client_name' => 'Document client', 'redirect_uris' => [$callback]],
            maxAgeSeconds: 300,
        ));
    $authorization = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => 'https://excubia.example.com/mcp',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
    ]);
    $administrator = mcpUser(RoleEnum::SuperAdmin);
    $this->actingAs(mcpUser());
    mcpConsentPage($this, $authorization)
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('client.metadataDocumentHost', 'metadata.example.com')
        ->where('client.redirectHost', 'return.example.com'));

    $this->putJson($settings, ['isEnabled' => false])->assertForbidden();
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('project.integrations.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('mcpOAuth.isCimdEnabled', true));
    $this->putJson($settings, ['isEnabled' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('isEnabled');
    $this->put($settings, ['isEnabled' => false])->assertRedirect();

    expect(Activity::query()->where('event', 'mcp_cimd_disabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()
        ->assertJsonMissingPath('client_id_metadata_document_supported')
        ->assertJsonPath('registration_endpoint', 'https://excubia.example.com/oauth/register');
    $this->getJson($authorization)->assertBadRequest()->assertJsonPath('error', 'invalid_client');

    $this->put($settings, ['isEnabled' => true])->assertRedirect();
    expect(Activity::query()->where('event', 'mcp_cimd_enabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->getJson($discovery)->assertOk()->assertJsonPath('client_id_metadata_document_supported', true);
});

it('persists the authorization code before redirecting an Inertia consent approval', function (): void {
    $this->withoutVite()->confirmOrdinarySensitiveRequests(false);
    $owner = mcpUser();
    signInForConfirmation($this, $owner);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Inertia consent client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    mcpConsentPage($this, '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => config('app.url').'/mcp',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use projects:read',
    ]))->assertOk();
    $approval = ['auth_token' => session('authToken'), 'scopes' => ['projects:read']];
    $context = $this->postJson('/oauth/authorize', $approval)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->assertDatabaseCount('oauth_auth_codes', 0);

    $response = $this->postJson('/oauth/authorize', $approval, [
        'X-Inertia' => 'true',
        'X-Identity-Confirmation' => $proof,
    ])->assertConflict()->assertHeader('X-Inertia-Location');
    $location = $response->headers->get('X-Inertia-Location');
    expect($location)->toStartWith($callback.'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $redirect);
    expect($redirect)->toHaveKey('code');
    $this->assertDatabaseHas('oauth_auth_codes', [
        'client_id' => $client,
        'user_id' => $owner->id,
        'revoked' => false,
    ]);
});

it('opens client registration only once the first administrator exists', function (): void {
    $register = fn () => $this->postJson('/oauth/register', [
        'client_name' => 'Unknown client',
        'redirect_uris' => ['http://127.0.0.1:9999/callback'],
        'token_endpoint_auth_method' => 'none',
    ]);

    $register()->assertNotFound();
    $this->assertDatabaseCount('oauth_clients', 0);

    mcpUser(RoleEnum::SuperAdmin);
    $register()->assertCreated();
});

it('connects a new client without key provisioning and blocks its token while the admin switch is off', function (): void {
    $this->withoutVite();
    $this->freezeSecond();
    config(['app.url' => 'https://excubia.example.com']);
    $resource = 'https://excubia.example.com/mcp';
    $callback = 'https://client.example.com/callback';

    mcpCall(null, 'ping')->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", scope="mcp:use", resource_metadata="https://excubia.example.com/.well-known/oauth-protected-resource/mcp"');
    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', $resource);
    $checkStatus = Artisan::call('mcp-oauth:check');
    expect($checkStatus)->toBe(0, Artisan::output());
    expect(DB::table('oauth_signing_keys')->count())->toBe(1);

    $owner = mcpUser();
    $admin = mcpUser(RoleEnum::SuperAdmin);
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Test client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
    ])->assertCreated()->json('client_id');
    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $authorizationUrl = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => $resource,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'state' => 'test-state',
        'scope' => 'mcp:use offline_access projects:read',
    ]);

    $secret = 'JBSWY3DPEHPK3PXP';
    $owner->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    signInForConfirmation($this, $owner);
    $assetVersion = app(HandleInertiaRequests::class)->version(Request::create($authorizationUrl));
    $page = mcpConsentPage($this, $authorizationUrl, ['X-Inertia' => 'true', 'X-Inertia-Version' => $assetVersion ?? ''])->assertOk()
        ->assertJsonPath('component', 'oauth/authorize')
        ->assertJsonPath('props.isApprovalStepUpRequired', true)
        ->assertJsonPath('props.options.canGrant', true)
        ->assertJsonCount(1, 'props.options.scopes')
        ->assertJsonPath('props.options.scopes.0.value', 'projects:read')
        ->assertJsonPath('props.options.organisations.0.value', $owner->organisation_id)
        ->assertJsonPath('props.options.organisations.0.label', Organisation::query()->findOrFail($owner->organisation_id)->name);
    $preview = route('passport.authorizations.effective-access', ['organisation' => $owner->organisation_id, 'scopes' => ['projects:read']]);
    $this->getJson($preview)->assertOk()
        ->assertJsonPath('can', 'This client can list projects in projects its owner can access.');
    $this->getJson(route('passport.authorizations.effective-access', ['organisation' => $owner->organisation_id, 'scopes' => ['reports:read']]))
        ->assertUnprocessable();
    $this->confirmOrdinarySensitiveRequests(false);
    $confirm = function (array $scopes) use ($page, $secret): array {
        $this->travel(30)->seconds();
        $draft = ['auth_token' => $page->json('props.authToken'), 'scopes' => $scopes];
        $context = $this->postJson('/oauth/authorize', $draft)->assertStatus(423)->json('context');
        $proof = identityProof($this, $context, 'password_and_totp', [
            'password' => 'password',
            'code' => (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30)),
        ])['proof'];

        return ['X-Identity-Confirmation' => $proof];
    };
    $this->withSession(['auth.password_confirmed_at' => now()->unix()])->postJson('/oauth/authorize', [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['projects:read'],
    ])->assertStatus(423);
    $this->postJson('/oauth/authorize', [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['reports:read'],
    ], $confirm(['reports:read']))->assertUnprocessable();
    $this->postJson('/oauth/authorize', [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['findings:write'],
    ], $confirm(['findings:write']))->assertUnprocessable();
    $authorization = $this->post('/oauth/authorize', [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['projects:read'],
    ], $confirm(['projects:read']))->assertRedirect();

    $this->confirmOrdinarySensitiveRequests();
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $redirect);
    expect($redirect)->toHaveKeys(['code', 'state', 'iss']);
    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'code' => $redirect['code'],
        'code_verifier' => $verifier,
        'resource' => $resource,
    ])->assertOk()->assertJsonPath('scope', 'mcp:use');

    $credential = ApiKey::query()->where('credential_kind', CredentialKindEnum::OauthGrant->value)->sole();
    $accessToken = $token->json('access_token');
    $this->freezeSecond();
    mcpCall($accessToken, 'tools/list')->assertOk();
    expect(DB::table('oauth_access_tokens')->where('grant_binding_id', $credential->public_id)->value('audience'))->toBe($resource);
    config(['api-keys.default_rate_limit_per_minute' => 1]);
    mcpCall($accessToken, 'tools/list')->assertTooManyRequests()
        ->assertJsonPath('error', 'temporarily_unavailable')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit-Policy', '"excubia-mcp-oauth";q=1;w=60')
        ->assertHeader('RateLimit', '"excubia-mcp-oauth";a=0;w=60');
    config(['api-keys.default_rate_limit_per_minute' => 60]);
    $this->get(route('connected-apps.index'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('connectedApps.0.id', $credential->public_id));

    $settingsUrl = route('project.integrations.mcp-oauth.update');
    $this->put($settingsUrl, ['isEnabled' => false])->assertForbidden();

    signInForConfirmation($this, $admin);
    $this->put($settingsUrl, ['isEnabled' => false])->assertRedirect();
    expect(Activity::query()->where('event', 'mcp_oauth_disabled')->sole()->causer?->is($admin))->toBeTrue();
    $this->artisan('mcp-oauth:check')->expectsOutput('Admin setting: off')->assertSuccessful();
    $this->get('/oauth/authorize')->assertNotFound();
    $this->postJson('/oauth/token', ['grant_type' => 'refresh_token'])->assertNotFound();
    mcpCall($accessToken, 'tools/list')->assertUnauthorized();
    mcpCall(mcpKey($owner), 'tools/list')->assertOk();

    config(['app.url' => '/missing-origin']);
    $this->putJson($settingsUrl, ['isEnabled' => true])->assertUnprocessable()->assertJsonValidationErrors('isEnabled');
    config(['app.url' => 'https://excubia.example.com']);
    $this->put($settingsUrl, ['isEnabled' => true])->assertRedirect();
    mcpCall($accessToken, 'tools/list')->assertOk();

    $this->actingAs($owner)->delete(route('connected-apps.destroy', $credential->public_id))->assertRedirect();
    mcpCall($accessToken, 'tools/list')->assertUnauthorized();
});

it('preserves API-key authentication when the OAuth transport adapter receives a key', function (): void {
    $adapter = app(ApiKeyAuthenticatorContract::class);
    $token = mcpKey(mcpUser());
    $request = Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    expect($adapter->isApiKeyShaped($token))->toBeTrue()
        ->and($adapter->authenticate($request, $token))->toBeInstanceOf(ApiKey::class);

    $invalid = Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer invalid']);
    expect(fn () => $adapter->authenticate($invalid, 'invalid'))->toThrow(HttpResponseException::class);
});

it('reports whether its revoke moved an OAuth grant from active to revoked', function (): void {
    $owner = mcpUser();
    $grant = ApiKey::factory()->for($owner, 'owner')->create([
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => Str::uuid()->toString(),
    ]);
    $grants = app(GrantStoreContract::class);

    expect($grants->revoke($grant->public_id, (string) $owner->id, RevocationReasonEnum::User))->toBeTrue()
        // Already revoked, here or by another path: the package records no second revoke.
        ->and($grants->revoke($grant->public_id, null, RevocationReasonEnum::Client))->toBeFalse()
        ->and($grants->revoke(Str::uuid()->toString(), null, RevocationReasonEnum::User))->toBeFalse()
        ->and($grant->fresh()->revocation_reason)->toBe(RevocationReasonEnum::User->value)
        ->and($grant->fresh()->revoked_by)->toBe($owner->id);
});

it('limits OAuth grant retention to revoked credentials and preserves API keys', function (): void {
    $owner = mcpUser();
    $administrator = User::factory()->create();
    $client = Str::uuid()->toString();
    $active = ApiKey::factory()->for($owner, 'owner')->create([
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => $client,
    ]);
    $apiKey = ApiKey::factory()->for($owner, 'owner')->create(['revoked_at' => now()->subDays(100)]);
    $grants = app(GrantStoreContract::class);

    expect($grants->everAuthorized([$client, Str::uuid()->toString()]))->toBe([$client])
        ->and($grants->purgeRevokedBefore(now()->subDays(90)->toDateTimeImmutable()))->toBe(0);
    $grants->revokeAllForClient($client, (string) $administrator->id, RevocationReasonEnum::Admin);
    expect($active->fresh()->revocation_reason)->toBe(RevocationReasonEnum::Admin->value)
        ->and($active->fresh()->revoked_by)->toBe($administrator->id);
    $active->fresh()->forceFill(['revoked_at' => now()->subDays(100)])->saveQuietly();
    expect($grants->purgeRevokedBefore(now()->subDays(90)->toDateTimeImmutable()))->toBe(1)
        ->and($active->fresh())->toBeNull()
        ->and($apiKey->fresh())->toBeInstanceOf(ApiKey::class);
});
