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
use App\Mcp\Adapters\AssistantMcpToolAdapter;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Project;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The MCP server (#234) over HTTP: off by default, a personal API key with `projects:read` that acts as
 * its owner, the Assistant tools only, logged. The write tools (#320) are in AiWriteToolsTest.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['excubia.mcp_enabled' => true]);
});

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
    $plainKey = mcpKey(mcpUser());
    $runtimeQueries = 0;
    DB::listen(function ($query) use (&$runtimeQueries): void {
        if (str_contains($query->sql, 'runtime_aggregates')) {
            $runtimeQueries++;
        }
    });

    $result = mcpToolResult(mcpCall($plainKey, 'tools/call', [
        'name' => 'get-runtime-summary',
        'arguments' => ['project' => $project->slug, 'range' => '14d'],
    ], 'get-runtime-summary')->assertOk());

    expect($result['runtime']['requests'])->toHaveKey('count', 12)->not->toHaveKey('timeline')
        ->and($result['runtime'])->not->toHaveKey('jobTimeline')
        ->and($runtimeQueries)->toBeLessThanOrEqual(4);
});

it('answers 404 while EXCUBIA_MCP_ENABLED is off, before looking at the key', function () {
    config(['excubia.mcp_enabled' => false]);

    mcpCall(mcpKey(mcpUser()), 'ping')->assertNotFound();
});

it('is off by default', function () {
    expect(require config_path('excubia.php'))->toHaveKey('mcp_enabled', false);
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
        ->assertForbidden()
        ->assertJsonPath('error', 'ip_not_allowed')
        ->assertJsonPath('message', 'API key is not allowed from this IP address.');
    expect((string) mcpCall($ipKey, 'ping')->headers->get('WWW-Authenticate'))->not->toContain('insufficient_scope');
});

it('lists the Assistant read tools to a key with every read scope, every one read-only, and only those enabled in Settings → AI', function () {
    $plainKey = mcpKey(mcpUser());

    $tools = collect(mcpCall($plainKey, 'tools/list')->assertOk()->json('result.tools'));

    expect($tools->pluck('name')->all())->toBe(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Read))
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
