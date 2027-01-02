<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Ai\Tools\ListAlertMutesTool;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\AiToolKindEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ExceptionStatusEnum;
use App\Enums\FindingDismissalKindEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Jobs\RunSystemReportJob;
use App\Models\Activity;
use App\Models\AlertLog;
use App\Models\AlertMute;
use App\Models\ApiKey;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use App\Services\AssistantApprovalService;
use App\Services\ProjectPerimeterService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Qiick\AiConversations\Models\ConversationContext;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The write tools of the Assistant and the MCP server (#320): each one through the Assistant and
 * through `/mcp`, the refusals (an `projects:read` key, the switches off, a missing permission, a
 * project the user cannot see), the in-app approval (approve, reject, "always" for the chat) and
 * the activity entries. The provider is faked; nothing leaves the test.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    Http::preventStrayRequests();
    Queue::fake();
});

function writerUser(RoleEnum $role = RoleEnum::Admin): User
{
    return assignTestRole(User::factory()->create(), $role->value);
}

function writerException(Project $project, string $fingerprint): ExceptionGroup
{
    return ExceptionGroup::query()->create([
        'project_id' => $project->id, 'fingerprint' => str_repeat($fingerprint, 64), 'environment' => 'production',
        'class' => 'RuntimeException', 'message' => 'Payment failed', 'frames' => [], 'previous' => [],
        'context_kind' => 'request', 'context_name' => 'checkout.store', 'count' => 1,
        'first_seen_at' => now(), 'last_seen_at' => now(), 'status' => 'open',
    ]);
}

function writerFinding(Project $project, string $subject = 'guzzlehttp/guzzle'): Finding
{
    return $project->findings()->create([
        'fingerprint' => hash('sha256', $subject), 'check_id' => 'composer-audit', 'severity' => 'high', 'status' => 'open',
        'finding' => ['checkId' => 'composer-audit', 'severity' => 'high', 'status' => 'fail', 'subject' => $subject, 'message' => 'Known vulnerability'],
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
}

/**
 * Runs a tool as the Assistant runs it (the approval is the agent loop's job, tested below).
 *
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function runWriteTool(string $name, User $user, array $arguments): array
{
    $class = ExcubiaAssistantAgent::TOOLS[$name];

    return json_decode((string) (new $class($user))->handle(new Request($arguments)), true);
}

/**
 * @param  list<ApiKeyScopeEnum>  $scopes
 */
function writerKey(User $user, ?array $scopes = null): string
{
    return app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Claude Code', $scopes ?? ApiKeyScopeEnum::scopesCreatorMayGrant($user), null));
}

/**
 * @param  array<string, mixed>  $params
 */
function writerMcp(string $plainKey, string $method, array $params = [], ?string $name = null): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [...$params, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-pest', 'version' => '1.0.0'],
        ]],
    ], array_filter([
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
        'Mcp-Name' => $name,
        'Authorization' => 'Bearer '.$plainKey,
    ]));
}

/**
 * @return list<string>
 */
function writerMcpToolNames(string $plainKey): array
{
    return collect(writerMcp($plainKey, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();
}

it('has no global write switch: writes follow approval and resource scopes (decision 2026-12-05)', function () {
    $config = require config_path('excubia.php');

    expect($config)->not->toHaveKeys(['ai_write_enabled', 'mcp_write_enabled'])
        ->and($config['mcp_enabled'])->toBeTrue()
        ->and(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Write))->toBe(['update-exception-status', 'assign-items', 'dismiss-finding', 'restore-finding', 'mute-alert', 'unmute-alert', 'refresh-report']);
});

it('resolves and reopens exception groups of one project with the bulk action, and logs the call', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $first = writerException($shop, 'a');
    $second = writerException($shop, 'b');
    $foreign = writerException(Project::factory()->create(['slug' => 'blog']), 'c');
    $admin = writerUser();

    expect(runWriteTool('update-exception-status', $admin, ['project' => 'shop', 'ids' => [$first->public_id, $second->public_id], 'status' => 'resolved']))
        ->toBe(['project' => 'shop', 'status' => 'resolved', 'selected' => 2, 'changed' => 2])
        ->and($first->fresh()->status)->toBe(ExceptionStatusEnum::Resolved)
        ->and(Activity::query()->where('event', 'status_changed')->where('causer_id', $admin->id)->count())->toBe(2)
        ->and(runWriteTool('update-exception-status', $admin, ['project' => 'shop', 'ids' => [$first->public_id, $foreign->public_id], 'status' => 'open']))->toHaveKey('error')
        ->and($first->fresh()->status)->toBe(ExceptionStatusEnum::Resolved)
        ->and(runWriteTool('update-exception-status', $admin, ['project' => 'shop', 'ids' => array_map(static fn (): string => (string) Str::uuid7(), range(1, 201)), 'status' => 'open']))->toHaveKey('error')
        ->and(runWriteTool('update-exception-status', $admin, ['project' => 'shop', 'ids' => [$first->public_id], 'status' => 'gone']))->toHaveKey('error');

    $activity = Activity::query()->where('log_name', 'ai')->where('event', 'ai_tool')->oldest('id')->first();

    expect($activity->causer_id)->toBe((string) $admin->id)
        ->and($activity->properties->only(['surface', 'tool', 'kind', 'status'])->all())->toBeSameJson(['surface' => 'assistant', 'tool' => 'update-exception-status', 'kind' => 'write', 'status' => 'ok'])
        ->and($activity->properties->has('arguments'))->toBeFalse()
        ->and(Activity::query()->where('event', 'ai_tool')->where('properties->status', 'error')->count())->toBe(3);
});

it('assigns exception groups and findings to me, to a user by email or to nobody, only to users who can see the project', function () {
    $shop = Project::factory()->create(['slug' => 'shop', 'visibility' => ProjectVisibilityEnum::Admins]);
    $group = writerException($shop, 'a');
    $finding = writerFinding($shop);
    $admin = writerUser();
    $otherAdmin = assignTestRole(User::factory()->create(['email' => 'ops@example.test']), RoleEnum::Admin->value);
    assignTestRole(User::factory()->create(['email' => 'reader@example.test']), RoleEnum::Reader->value);

    $result = runWriteTool('assign-items', $admin, ['project' => 'shop', 'exception_group_ids' => [$group->public_id], 'assignee' => 'me']);

    expect($result)->toBe(['project' => 'shop', 'type' => 'exception_groups', 'count' => 1, 'isAssigned' => true])
        ->and($group->fresh()->assigned_user_id)->toBe($admin->id)
        ->and(runWriteTool('assign-items', $admin, ['project' => 'shop', 'finding_fingerprints' => [$finding->fingerprint], 'assignee' => 'OPS@example.test'])['count'])->toBe(1)
        ->and($finding->fresh()->assigned_user_id)->toBe($otherAdmin->id)
        ->and($finding->events()->where('event', 'assigned')->exists())->toBeTrue()
        // A reader cannot see an admin-only project, and an unknown address gets the same answer.
        ->and(runWriteTool('assign-items', $admin, ['project' => 'shop', 'finding_fingerprints' => [$finding->fingerprint], 'assignee' => 'reader@example.test']))->toBe(['error' => 'No active user with this email address can see the project.'])
        ->and(runWriteTool('assign-items', $admin, ['project' => 'shop', 'finding_fingerprints' => [$finding->fingerprint], 'assignee' => 'nobody@example.test']))->toBe(['error' => 'No active user with this email address can see the project.'])
        ->and(runWriteTool('assign-items', $admin, ['project' => 'shop', 'exception_group_ids' => [$group->public_id], 'finding_fingerprints' => [$finding->fingerprint], 'assignee' => 'me']))->toHaveKey('error');

    runWriteTool('assign-items', $admin, ['project' => 'shop', 'exception_group_ids' => [$group->public_id], 'assignee' => 'nobody']);

    expect($group->fresh()->assigned_user_id)->toBeNull();
});

it('dismisses, snoozes and restores a finding by its fingerprint from SearchFindings', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $finding = writerFinding($shop);
    $admin = writerUser();
    $until = now()->addWeek()->toDateString();
    $target = ['project' => 'shop', 'fingerprint' => $finding->fingerprint, 'kind' => 'false_positive'];

    expect(runWriteTool('dismiss-finding', $admin, [...$target, 'reason' => 'Dev only', 'until' => $until]))
        ->toBe(['project' => 'shop', 'fingerprint' => $finding->fingerprint, 'isDismissed' => true, 'kind' => 'false_positive', 'until' => $until])
        ->and($finding->fresh()->dismissed_kind)->toBe(FindingDismissalKindEnum::FalsePositive)
        ->and($finding->fresh()->dismissed_reason)->toBe('Dev only')
        ->and($finding->fresh()->dismissed_until?->toDateString())->toBe($until)
        ->and(runWriteTool('dismiss-finding', $admin, [...$target, 'reason' => '']))->toHaveKey('error')
        ->and(runWriteTool('dismiss-finding', $admin, [...$target, 'reason' => 'x', 'until' => '2020-01-01']))->toHaveKey('error')
        ->and(runWriteTool('dismiss-finding', $admin, [...$target, 'fingerprint' => str_repeat('0', 64), 'reason' => 'x']))->toHaveKey('error');

    expect(runWriteTool('restore-finding', $admin, ['project' => 'shop', 'fingerprint' => $finding->fingerprint])['isDismissed'])->toBeFalse()
        ->and($finding->fresh()->dismissed_at)->toBeNull()
        ->and($finding->events()->pluck('event')->map->value->all())->toBe(['dismissed', 'undismissed'])
        ->and(runWriteTool('restore-finding', $admin, ['project' => 'shop', 'fingerprint' => $finding->fingerprint]))->toHaveKey('note');
});

it('advertises and validates the required dismissal kind over MCP', function () {
    config(['excubia.mcp_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    $finding = writerFinding($shop);
    $key = writerKey(writerUser(), [ApiKeyScopeEnum::FindingsWrite]);
    $tools = writerMcp($key, 'tools/list')->assertOk()->json('result.tools');
    $schema = collect($tools)->firstWhere('name', 'dismiss-finding')['inputSchema'];

    expect($schema['required'])->toContain('kind')
        ->and($schema['properties']['kind']['enum'])->toBe(['accepted_risk', 'false_positive', 'fixed_elsewhere']);

    $arguments = ['project' => 'shop', 'fingerprint' => $finding->fingerprint, 'reason' => 'Accepted for now'];

    foreach ([[], ['kind' => 'unknown'], ['kind' => ['accepted_risk']]] as $kindInput) {
        writerMcp($key, 'tools/call', ['name' => 'dismiss-finding', 'arguments' => [...$arguments, ...$kindInput]], 'dismiss-finding')
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', fn (string $text): bool => str_contains($text, 'kind'));
    }

    expect($finding->fresh()->dismissed_at)->toBeNull()->and($finding->events()->exists())->toBeFalse();
});

it('gives SearchFindings results the fingerprint the finding tools take', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $shop->healthReports()->create([
        'batch_id' => (string) Str::uuid(), 'received_at' => now(), 'generated_at' => now(),
        'report' => ['schemaVersion' => 1, 'checks' => [['checkId' => 'composer-audit', 'name' => 'Composer audit', 'status' => 'fail', 'findings' => [['checkId' => 'composer-audit', 'severity' => 'high', 'status' => 'fail', 'subject' => 'guzzlehttp/guzzle', 'advisoryId' => 'GHSA-1', 'message' => 'Advisory']]]]],
    ]);

    expect(runWriteTool('search-findings', writerUser(), ['project' => 'shop'])['findings'][0]['fingerprint'])
        ->toBe(hash('sha256', "composer-audit\0guzzlehttp/guzzle\0GHSA-1"));
});

it('mutes an alert event and opens a maintenance window, and undoes both', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $admin = writerUser();

    expect(runWriteTool('mute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale', 'duration' => '7d']))
        ->toBe(['error' => 'This project has sent no alert of this event yet, so there is nothing to mute.']);

    AlertLog::query()->create(['uuid' => (string) Str::uuid(), 'project_id' => $shop->id, 'event' => 'project.stale', 'severity' => 'high', 'summary' => 'Shop stopped reporting', 'status' => AlertLog::SENT, 'deliveries' => []]);
    $muted = runWriteTool('mute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale', 'duration' => '7d']);
    $window = runWriteTool('mute-alert', $admin, ['project' => 'shop', 'target' => 'maintenance_window', 'name' => 'Deploy', 'recurrence' => 'once', 'timezone' => 'Europe/Rome', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d\TH:i')]);

    expect($muted['mute']['event'])->toBe('project.stale')
        ->and(AlertMute::query()->sole()->subject)->toBeNull()
        ->and($window['maintenanceWindow']['name'])->toBe('Deploy')
        ->and(MaintenanceWindow::query()->sole()->timezone)->toBe('Europe/Rome')
        ->and(runWriteTool('mute-alert', $admin, ['project' => 'shop', 'target' => 'maintenance_window', 'name' => 'Bad', 'recurrence' => 'once', 'timezone' => 'UTC', 'starts_at' => '2030-01-02T10:00', 'ends_at' => '2030-01-01T10:00']))->toHaveKey('error');

    expect(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale'])['endedMutes'])->toBe(1)
        ->and(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'maintenance_window', 'maintenance_window_id' => $window['maintenanceWindow']['id']])['closedMaintenanceWindowId'])->toBe($window['maintenanceWindow']['id'])
        ->and(AlertMute::query()->count() + MaintenanceWindow::query()->count())->toBe(0);
});

it('lists the mutes and maintenance windows someone else opened, and ends them with an audit entry', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $colleague = User::factory()->create(['first_name' => 'Assigned', 'last_name' => 'Person']);
    $admin = writerUser();
    $mute = fn (array $values = []): AlertMute => AlertMute::query()->create(['project_id' => $shop->id, 'event' => 'finding.new', 'user_id' => $colleague->id, ...$values]);
    $rule = $mute();
    $issue = $mute(['subject' => 'app/Secret/SecretPathAction.php', 'label' => 'New finding (assigned to Assigned Person)', 'until' => now()->addDay()]);
    $mute(['until' => now()->subMinute()]);
    AlertMute::query()->create(['project_id' => Project::factory()->create()->id, 'event' => 'finding.new']);
    $window = fn (array $values): MaintenanceWindow => MaintenanceWindow::query()->create(['project_id' => $shop->id, 'name' => 'Deploy', 'timezone' => 'UTC', 'recurrence' => MaintenanceWindow::ONCE, ...$values]);
    $open = $window(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $upcoming = $window(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
    $window(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);

    $mutes = runWriteTool('list-alert-mutes', $admin, ['project' => 'shop', 'target' => 'rule']);
    $windows = runWriteTool('list-alert-mutes', $admin, ['project' => 'shop', 'target' => 'maintenance_window']);

    expect(array_column($mutes['mutes'], 'isIssue', 'id'))->toBe([$issue->public_id => true, $rule->public_id => false])
        ->and(array_column($mutes['mutes'], 'isMine'))->toBe([false, false])
        ->and(json_encode($mutes))->not->toContain('Assigned Person')->not->toContain('SecretPathAction')
        ->and(array_column($windows['maintenanceWindows'], 'isActive', 'id'))->toBe([$upcoming->public_id => false, $open->public_id => true]);

    // One mute by its id leaves the other mute of the same event alone.
    expect(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'mute_id' => $issue->public_id]))
        ->toBe(['project' => 'shop', 'event' => 'finding.new', 'endedMutes' => 1])
        ->and($rule->fresh())->not->toBeNull()
        ->and($issue->fresh())->toBeNull()
        ->and(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'maintenance_window', 'maintenance_window_id' => $open->public_id]))->toHaveKey('closedMaintenanceWindowId')
        ->and(Activity::query()->whereIn('event', [ActivityEventEnum::AlertUnmuted->value, ActivityEventEnum::MaintenanceWindowDeleted->value])->pluck('causer_id')->all())->toEqual([$admin->id, $admin->id]);
});

it('pages the alert mutes by cursor, so the 101st is reachable', function () {
    $admin = writerUser();
    $shop = Project::factory()->create(['slug' => 'shop']);
    AlertMute::query()->insert(array_map(fn (int $index): array => ['project_id' => $shop->id, 'public_id' => (string) Str::uuid7(), 'event' => 'finding.new', 'subject' => "finding-{$index}", 'created_at' => now(), 'updated_at' => now()], range(1, ListAlertMutesTool::LIMIT + 1)));
    $oldest = AlertMute::query()->orderBy('public_id')->firstOrFail();

    $first = runWriteTool('list-alert-mutes', $admin, ['project' => 'shop', 'target' => 'rule']);
    $second = runWriteTool('list-alert-mutes', $admin, ['project' => 'shop', 'target' => 'rule', 'cursor' => $first['nextCursor']]);

    expect($first['mutes'])->toHaveCount(ListAlertMutesTool::LIMIT)
        ->and($first['isTruncated'])->toBeTrue()
        ->and(array_column($second['mutes'], 'id'))->toBe([$oldest->public_id])
        ->and($second['nextCursor'])->toBeNull();
});

it('ends every mute of an event in ID pages', function () {
    $admin = writerUser();
    $shop = Project::factory()->create(['slug' => 'shop']);
    AlertMute::query()->insert(array_map(fn (int $index): array => ['project_id' => $shop->id, 'public_id' => (string) Str::uuid7(), 'event' => 'finding.new', 'subject' => "finding-{$index}", 'created_at' => now(), 'updated_at' => now()], range(1, 101)));
    AlertMute::query()->create(['project_id' => $shop->id, 'event' => 'project.stale']);

    expect(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'event' => 'finding.new'])['endedMutes'])->toBe(101)
        ->and(AlertMute::query()->pluck('event')->all())->toBe(['project.stale']);
});

it('ends no mute for an ambiguous, unknown or foreign id', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $foreign = AlertMute::query()->create(['project_id' => Project::factory()->create()->id, 'event' => 'finding.new']);
    $own = AlertMute::query()->create(['project_id' => $shop->id, 'event' => 'finding.new']);
    $admin = writerUser();

    expect(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'mute_id' => $foreign->public_id]))->toBe(['error' => 'This project has no mute with this id.'])
        ->and(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule', 'mute_id' => $own->public_id, 'event' => 'finding.new']))->toHaveKey('error')
        ->and(runWriteTool('unmute-alert', $admin, ['project' => 'shop', 'target' => 'rule']))->toHaveKey('error')
        ->and(AlertMute::query()->count())->toBe(2);
});

it('lists mutes and windows only for someone who may end them, and only within the scope of the key', function () {
    config(['excubia.mcp_enabled' => true]);
    Project::factory()->create(['slug' => 'shop']);
    $admin = writerUser();
    $list = fn (string $key, string $target): TestResponse => writerMcp($key, 'tools/call', ['name' => 'list-alert-mutes', 'arguments' => ['project' => 'shop', 'target' => $target]], 'list-alert-mutes')->assertOk();

    expect(runWriteTool('list-alert-mutes', writerUser(RoleEnum::Reader), ['project' => 'shop', 'target' => 'rule']))
        ->toBe(['error' => 'The user lacks the permission for this action on this project.'])
        ->and(writerMcpToolNames(writerKey($admin, [ApiKeyScopeEnum::ProjectsRead])))->not->toContain('list-alert-mutes');

    $key = writerKey($admin, [ApiKeyScopeEnum::AlertsWrite]);
    $list($key, 'rule')->assertJsonPath('result.isError', false);
    $list($key, 'maintenance_window')->assertJsonPath('result.isError', true);
});

it('hides the mute list with the write tools from a key whose perimeter refuses MCP writes', function () {
    config(['excubia.mcp_enabled' => true]);
    Project::factory()->create(['slug' => 'shop']);
    $plainKey = writerKey(writerUser());
    $perimeter = Mockery::mock(app(ProjectPerimeterService::class));
    $perimeter->shouldReceive('allowsMcp')->andReturnUsing(fn (ApiKey $key, bool $isWrite): bool => ! $isWrite);
    $this->instance(ProjectPerimeterService::class, $perimeter);

    expect(writerMcpToolNames($plainKey))->toContain('list-projects')->not->toContain('list-alert-mutes')->not->toContain('unmute-alert')
        ->and(app(ApiKeyEffectiveAccessService::class)->forKey(ApiKey::query()->sole())['can'])->toContain('list projects')->not->toContain('list alert mutes');

    writerMcp($plainKey, 'tools/call', ['name' => 'list-alert-mutes', 'arguments' => ['project' => 'shop', 'target' => 'rule']], 'list-alert-mutes')
        ->assertJsonPath('error.code', -32602);
});

it('refreshes only the system report', function () {
    Project::factory()->create(['slug' => 'excubia', 'is_system' => true]);
    Project::factory()->create(['slug' => 'shop']);
    $admin = writerUser();

    expect(runWriteTool('refresh-report', $admin, ['project' => 'excubia']))->toBe(['project' => 'excubia', 'isStarted' => true])
        ->and(runWriteTool('refresh-report', $admin, ['project' => 'shop']))->toHaveKey('error');

    Queue::assertPushed(RunSystemReportJob::class, 1);
});

it('refuses a user without the permission and a project the user cannot see, and changes nothing', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $vault = Project::factory()->create(['slug' => 'vault', 'visibility' => ProjectVisibilityEnum::Admins]);
    $shopGroup = writerException($shop, 'a');
    $vaultGroup = writerException($vault, 'b');
    $reader = writerUser(RoleEnum::Reader);

    expect(runWriteTool('update-exception-status', $reader, ['project' => 'shop', 'ids' => [$shopGroup->public_id], 'status' => 'resolved']))
        ->toBe(['error' => 'The user lacks the permission for this action on this project.']);

    $reader->givePermissionTo(PermissionEnum::CanManageExceptions->value);

    expect(runWriteTool('update-exception-status', $reader->fresh(), ['project' => 'vault', 'ids' => [$vaultGroup->public_id], 'status' => 'resolved']))
        ->toBe(['error' => 'No project matches this slug. Call ListProjects for the slugs.'])
        ->and(runWriteTool('update-exception-status', User::factory()->create(), ['project' => 'shop', 'ids' => [$shopGroup->public_id], 'status' => 'resolved']))->toHaveKey('error')
        ->and($shopGroup->fresh()->status)->toBe(ExceptionStatusEnum::Open)
        ->and($vaultGroup->fresh()->status)->toBe(ExceptionStatusEnum::Open)
        ->and(runWriteTool('update-exception-status', $reader->fresh(), ['project' => 'shop', 'ids' => [$shopGroup->public_id], 'status' => 'resolved'])['changed'])->toBe(1);
});

it('serves the write tools over MCP only with their resource scope', function () {
    config(['excubia.mcp_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    $group = writerException($shop, 'a');
    $admin = writerUser();
    $readKey = writerKey($admin, array_values(array_filter(ApiKeyScopeEnum::cases(), fn (ApiKeyScopeEnum $scope): bool => ! $scope->isWrite())));
    $writeKey = writerKey($admin);

    expect(writerMcpToolNames($writeKey))->not->toContain('unmute-alert');
    app(SettingsRepositoryService::class)->save(['ai_disabled_tools' => []]);
    $tools = collect(writerMcp($writeKey, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools->keys()->all())->toBe(array_keys(ExcubiaAssistantAgent::TOOLS))
        ->and($tools['update-exception-status']['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => false])
        ->and($tools['unmute-alert']['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => true])
        ->and($tools['list-projects']['annotations'])->toMatchArray(['readOnlyHint' => true, 'idempotentHint' => true])
        // The one read tool behind a write scope: only who may end a mute can list them.
        ->and(writerMcpToolNames($readKey))->toBe(array_values(array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Read), ['list-alert-mutes'])));

    writerMcp($readKey, 'tools/call', ['name' => 'update-exception-status', 'arguments' => ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'resolved']], 'update-exception-status')
        ->assertJsonPath('error.code', -32602);
    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Open);

    writerMcp($writeKey, 'tools/call', ['name' => 'update-exception-status', 'arguments' => ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'resolved']], 'update-exception-status')
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $activity = Activity::query()->where('log_name', 'ai')->where('event', 'ai_tool')->sole();

    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Resolved)
        ->and($activity->properties->only(['surface', 'tool', 'status'])->all())->toBeSameJson(['surface' => 'mcp', 'tool' => 'update-exception-status', 'status' => 'ok']);
});

it('returns a target validation error for non-string mute targets over MCP', function (array|object $target) {
    config(['excubia.mcp_enabled' => true]);
    Project::factory()->create(['slug' => 'shop']);
    $writeKey = writerKey(writerUser());

    $response = writerMcp($writeKey, 'tools/call', [
        'name' => 'mute-alert',
        'arguments' => ['project' => 'shop', 'target' => $target],
    ], 'mute-alert')->assertOk()->assertJsonPath('result.isError', true);

    $messages = json_decode($response->json('result.content.0.text'), true);
    expect($messages['error'])->toContain('target');
})->with([
    'object' => fn (): object => (object) ['name' => 'rule'],
    'array' => [['rule']],
]);

it('runs every write tool over MCP with its resource write scope', function (string $name, array $arguments) {
    config(['excubia.mcp_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    Project::factory()->create(['slug' => 'excubia', 'is_system' => true]);
    $group = writerException($shop, 'a');
    $finding = writerFinding($shop);
    $finding->forceFill(['dismissed_at' => now(), 'dismissed_reason' => 'Old'])->save();
    AlertLog::query()->create(['uuid' => (string) Str::uuid(), 'project_id' => $shop->id, 'event' => 'project.stale', 'severity' => 'high', 'summary' => 'Shop', 'status' => AlertLog::SENT, 'deliveries' => []]);
    $window = MaintenanceWindow::query()->create(['project_id' => $shop->id, 'name' => 'Deploy', 'recurrence' => MaintenanceWindow::WEEKLY, 'timezone' => 'UTC', 'weekdays' => [1], 'start_time' => '02:00', 'duration_minutes' => 30]);
    $placeholders = ['{group}' => $group->public_id, '{fingerprint}' => $finding->fingerprint, '{window}' => $window->public_id];
    $arguments = array_map(fn (mixed $value): mixed => is_array($value) ? array_map(fn (mixed $item): mixed => $placeholders[$item] ?? $item, $value) : ($placeholders[$value] ?? $value), $arguments);

    app(SettingsRepositoryService::class)->save(['ai_disabled_tools' => []]);
    writerMcp(writerKey(writerUser()), 'tools/call', ['name' => $name, 'arguments' => $arguments], $name)
        ->assertOk()
        ->assertJsonPath('result.isError', false);
})->with([
    'update-exception-status' => ['update-exception-status', ['project' => 'shop', 'ids' => ['{group}'], 'status' => 'ignored']],
    'assign-items' => ['assign-items', ['project' => 'shop', 'exception_group_ids' => ['{group}'], 'assignee' => 'me']],
    'dismiss-finding' => ['dismiss-finding', ['project' => 'shop', 'fingerprint' => '{fingerprint}', 'kind' => 'false_positive', 'reason' => 'Dev only']],
    'restore-finding' => ['restore-finding', ['project' => 'shop', 'fingerprint' => '{fingerprint}']],
    'mute-alert' => ['mute-alert', ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale', 'duration' => '1h']],
    'unmute-alert' => ['unmute-alert', ['project' => 'shop', 'target' => 'maintenance_window', 'maintenance_window_id' => '{window}']],
    'refresh-report' => ['refresh-report', ['project' => 'excubia']],
]);

it('pauses an assistant turn on a write call until the user approves it', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    $group = writerException($shop, 'a');
    $admin = writerUser();
    // The provider's HTTP API is faked rather than the agent: laravel/ai runs no tool when it
    // resumes a faked agent, and this test proves the approved call runs.
    Http::fake(['*/api/chat' => Http::sequence()
        ->push(['model' => 'qwen', 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['id' => 'call_1', 'function' => ['name' => 'UpdateExceptionStatusTool', 'arguments' => ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'resolved']]],
        ]]])
        ->push(['model' => 'qwen', 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Resolved the payment exception.']]),
    ]);

    $this->actingAs($admin)->postJson(route('ai.store'), ['message' => 'Resolve the payment exception on shop'])
        ->assertOk()
        ->assertJsonPath('messages.1.pending_approvals.0.tool', 'update-exception-status')
        ->assertJsonPath('messages.1.pending_approvals.0.arguments.status', 'resolved');

    $conversationId = Conversation::query()->sole()->getKey();
    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Open);

    $this->actingAs($admin)->get(route('ai.show', $conversationId))
        ->assertInertia(fn (Assert $page) => $page->where('messages.1.pending_approvals.0.id', 'call_1'));

    $this->actingAs(writerUser())->post(route('ai.approvals', $conversationId), ['approved' => true])->assertForbidden();

    $this->actingAs($admin)->post(route('ai.approvals', $conversationId), ['approved' => true])
        ->assertRedirect(route('ai.show', $conversationId));

    $approval = Activity::query()->where('event', 'ai_tool_approval')->sole();

    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Resolved)
        ->and($approval->properties->only(['surface', 'tool', 'decision', 'isAlways'])->all())->toBeSameJson(['surface' => 'assistant', 'tool' => 'update-exception-status', 'decision' => 'approved', 'isAlways' => false])
        ->and(Activity::query()->where('event', 'ai_tool')->sole()->properties['surface'])->toBe('assistant');

    $this->actingAs($admin)->get(route('ai.show', $conversationId))
        ->assertInertia(fn (Assert $page) => $page
            ->where('messages.1.pending_approvals', [])
            ->where('messages.1.content', 'Resolved the payment exception.'));

    $this->actingAs($admin)->postJson(route('ai.approvals', $conversationId), ['approved' => true])->assertUnprocessable();
});

it('keeps a slow approval locked until its write results are recorded', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $group = writerException(Project::factory()->create(['slug' => 'shop']), 'a');
    $member = writerUser();
    Http::fake(['*/api/chat' => Http::sequence()
        ->push(['model' => 'qwen', 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['id' => 'slow_call', 'function' => ['name' => 'UpdateExceptionStatusTool', 'arguments' => ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'resolved']]],
        ]]])
        ->push(['model' => 'qwen', 'done_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Resolved.']]),
    ]);

    $conversationId = $this->actingAs($member)->postJson(route('ai.store'), ['message' => 'Resolve it'])
        ->assertOk()->json('conversationId');
    $hasAttemptedDuplicate = false;
    Activity::created(function (Activity $activity) use ($member, $conversationId, &$hasAttemptedDuplicate): void {
        if ($activity->event !== 'ai_tool' || $hasAttemptedDuplicate) {
            return;
        }

        // The tool has run and the SDK has yet to store its result. The decision is still live.
        $hasAttemptedDuplicate = true;
        $turnStartedAt = now();
        $this->travelTo($turnStartedAt->copy()->addMinutes(5));

        try {
            expect(fn () => app(AssistantApprovalService::class)->resolve($member, $conversationId, true, false))
                ->toThrow(ConflictHttpException::class, 'An assistant turn is already running.');
            // Twelve steps with two 180-second requests and a ten-second retry delay each.
            $this->travelTo($turnStartedAt->copy()->addMinutes(74));
            expect(fn () => (new ExcubiaAssistantAgent($member))->continue($conversationId, as: $member)->prompt('A competing reply'))
                ->toThrow(ConflictHttpException::class, 'An assistant turn is already running.');
        } finally {
            $this->travelBack();
        }
    });

    $this->postJson(route('ai.approvals', $conversationId), ['approved' => true])->assertOk();
    expect($hasAttemptedDuplicate)->toBeTrue()
        ->and(Activity::query()->where('event', 'ai_tool')->count())->toBe(1)
        ->and($group->fresh()->status)->toBe(ExceptionStatusEnum::Resolved);
});

it('does not resume or expose an expired approval', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $project = Project::factory()->create(['slug' => 'shop']);
    $group = writerException($project, 'a');
    $member = writerUser();
    ExcubiaAssistantAgent::fake([
        new ToolCall('expired_call', 'UpdateExceptionStatusTool', ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'resolved']),
    ])->preventStrayPrompts();

    $conversationId = $this->actingAs($member)->postJson(route('ai.store'), ['message' => 'Resolve it'])
        ->assertOk()
        ->assertJsonPath('messages.1.pending_approvals.0.id', 'expired_call')
        ->json('conversationId');
    $this->travel(16)->minutes();

    $this->get(route('ai.show', $conversationId))
        ->assertInertia(fn (Assert $page) => $page->where('messages.1.pending_approvals', []));
    $this->postJson(route('ai.approvals', $conversationId), ['approved' => true])->assertUnprocessable();
    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Open);
});

it('skips a rejected write call and tells the model', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $group = writerException(Project::factory()->create(['slug' => 'shop']), 'a');
    $admin = writerUser();
    ExcubiaAssistantAgent::fake([
        new ToolCall('call_1', 'UpdateExceptionStatusTool', ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'ignored']),
        'Left it open.',
    ]);

    $this->actingAs($admin)->postJson(route('ai.store'), ['message' => 'Ignore it']);
    $conversationId = Conversation::query()->sole()->getKey();

    $this->actingAs($admin)->postJson(route('ai.approvals', $conversationId), ['approved' => false, 'always' => true])
        ->assertOk()
        ->assertJsonPath('messages.1.pending_approvals', []);

    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Open)
        ->and(Activity::query()->where('event', 'ai_tool_approval')->sole()->properties['decision'])->toBe('rejected')
        ->and(Activity::query()->where('event', 'ai_tool')->exists())->toBeFalse();
});

it('stops asking for a tool approved "always" in the same conversation only', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    $first = writerException($shop, 'a');
    $second = writerException($shop, 'b');
    $third = writerException($shop, 'c');
    $admin = writerUser();
    ExcubiaAssistantAgent::fake([
        new ToolCall('call_1', 'UpdateExceptionStatusTool', ['project' => 'shop', 'ids' => [$first->public_id], 'status' => 'resolved']),
        'Done.',
        new ToolCall('call_2', 'UpdateExceptionStatusTool', ['project' => 'shop', 'ids' => [$second->public_id], 'status' => 'resolved']),
        'Done again.',
        new ToolCall('call_3', 'UpdateExceptionStatusTool', ['project' => 'shop', 'ids' => [$third->public_id], 'status' => 'resolved']),
    ]);

    $this->actingAs($admin)->postJson(route('ai.store'), ['message' => 'Resolve the first']);
    $conversationId = Conversation::query()->sole()->getKey();
    $this->actingAs($admin)->postJson(route('ai.approvals', $conversationId), ['approved' => true, 'always' => true])->assertOk();
    expect(ConversationContext::query()->where('conversation_id', $conversationId)->sole()->getAttribute('metadata'))
        ->toBe(['always_approved_tools' => ['update-exception-status']]);

    $this->actingAs($admin)->postJson(route('ai.store'), ['message' => 'And the second', 'conversation_id' => $conversationId])
        ->assertOk()
        ->assertJsonPath('messages.3.content', 'Done again.')
        ->assertJsonPath('messages.3.pending_approvals', []);

    expect($second->fresh()->status)->toBe(ExceptionStatusEnum::Resolved);

    // A new conversation asks again.
    $this->actingAs($admin)->postJson(route('ai.store'), ['message' => 'And the third'])
        ->assertJsonPath('messages.1.pending_approvals.0.id', 'call_3');

    expect($third->fresh()->status)->toBe(ExceptionStatusEnum::Open);

    $this->actingAs($admin)->delete(route('ai.conversations.destroy'), ['ids' => [$conversationId]]);
    expect(cache()->has('assistant-always-approved:'.$conversationId))->toBeFalse()
        ->and(ConversationContext::query()->where('conversation_id', $conversationId)->exists())->toBeFalse();
});

it('asks for fresh approval for alert changes even with an older remembered approval', function (string $tool, string $toolClass, array $arguments): void {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true, 'ai_disabled_tools' => []]);
    Project::factory()->create(['slug' => 'shop']);
    ExcubiaAssistantAgent::fake([
        new ToolCall('first_alert_call', $toolClass, $arguments),
        'Done.',
        new ToolCall('second_alert_call', $toolClass, $arguments),
    ]);

    $this->actingAs(writerUser())->postJson(route('ai.store'), ['message' => 'Update the alert settings for Shop'])
        ->assertOk()
        ->assertJsonPath('messages.1.pending_approvals.0.can_approve_always', false);

    $conversationId = Conversation::query()->sole()->getKey();
    $this->postJson(route('ai.approvals', $conversationId), ['approved' => true, 'always' => true])->assertOk();
    $context = ConversationContext::query()->where('conversation_id', $conversationId)->sole();

    expect($context->metadata['always_approved_tools'] ?? [])->toBe([])
        ->and(Activity::query()->where('event', 'ai_tool_approval')->sole()->properties['isAlways'])->toBeFalse();

    $context->forceFill(['metadata' => ['always_approved_tools' => [$tool]]])->save();
    $this->postJson(route('ai.store'), ['message' => 'Update the alert settings again', 'conversation_id' => $conversationId])
        ->assertOk()
        ->assertJsonPath('messages.3.pending_approvals.0.id', 'second_alert_call');
})->with([
    'mute' => ['mute-alert', 'MuteAlertTool', ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale', 'duration' => '1h']],
    'unmute' => ['unmute-alert', 'UnmuteAlertTool', ['project' => 'shop', 'target' => 'rule', 'event' => 'project.stale']],
]);

it('keeps the existing read tool choices and defaults only eligible write tools on', function () {
    $administrator = writerUser(RoleEnum::SuperAdmin);
    app(SettingsRepositoryService::class)->save(['ai_enabled_tools' => ['list-projects']]);

    $writeTools = array_values(array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Write), ['unmute-alert']));
    expect(app(SettingsRepositoryService::class)->aiEnabledTools())->toBe(['list-projects', ...$writeTools]);

    $this->actingAs($administrator)
        ->put(route('ai-tools.update'), ['tools' => ['list-projects', 'assign-items']])
        ->assertRedirect(route('ai-tools.edit'));

    expect(collect((new ExcubiaAssistantAgent(writerUser()))->tools())->map(fn (object $tool): string => $tool::class)->all())
        ->toBe([ExcubiaAssistantAgent::TOOLS['list-projects'], ExcubiaAssistantAgent::TOOLS['assign-items']]);

    $this->actingAs($administrator)->get(route('ai-settings.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('isWriteEnabled')
            ->missing('isMcpWriteEnabled'));

    $this->actingAs($administrator)->get(route('ai-tools.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tools.10.name', 'update-exception-status')
            ->where('tools.10.kind', 'write'));
});

it('lets a super-admin\'s key use every permission in the MCP tools, never the super-admin pass', function () {
    config(['excubia.mcp_enabled' => true]);
    $shop = Project::factory()->create(['slug' => 'shop']);
    Project::factory()->create(['slug' => 'vault', 'visibility' => ProjectVisibilityEnum::Admins]);
    $group = writerException($shop, 'a');
    // Decision 2026-11-26: the owner's ceiling is every PermissionEnum case, but the
    // super-admin pass (here: admins-only projects) never reaches the key.
    $owner = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $plainKey = writerKey($owner);

    $projects = json_decode((string) writerMcp($plainKey, 'tools/call', ['name' => 'list-projects', 'arguments' => []], 'list-projects')
        ->assertOk()->json('result.content.0.text'), true);

    expect(collect($projects['projects'])->pluck('slug')->all())->toBe(['shop']);

    writerMcp($plainKey, 'tools/call', ['name' => 'update-exception-status', 'arguments' => ['project' => 'shop', 'ids' => [$group->public_id], 'status' => 'ignored']], 'update-exception-status')
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    expect($group->fresh()->status)->toBe(ExceptionStatusEnum::Ignored);
});

it('offers a super-admin alone every scope, so they can create a key without another role', function () {
    $superAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    expect(ApiKeyScopeEnum::scopesCreatorMayGrant($superAdmin))->toBe(ApiKeyScopeEnum::cases());

    $this->actingAs($superAdmin)
        ->post(route('api-keys.store'), ['name' => 'Agent', 'scopes' => ['projects:read'], 'expires_at' => now()->addDays(30)->toIso8601String()])
        ->assertSessionHasNoErrors();
});

it('offers no scope to a user without can-use-ai', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

    expect(ApiKeyScopeEnum::scopesCreatorMayGrant($reader))->toBe([]);
});
