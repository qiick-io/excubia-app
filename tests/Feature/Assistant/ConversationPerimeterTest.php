<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Data\ApiKeyData;
use App\Enums\AiToolKindEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Jobs\ReplyToAssistantConversationJob;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\PersonalDataExportService;
use App\Services\ProjectPerimeterService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Laravel\AccessContext;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\Audit\Models\Activity;

beforeEach(function (): void {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $this->seed(PermissionSeeder::class);
});

function assistantPerimeterMember(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
}

function moveAssistantPerimeterMember(User $member): Organisation
{
    $organisation = (new Organisation)->forceFill(['name' => 'Second organisation']);
    $organisation->save();
    $member->principal()->update(['organisation_id' => $organisation->id]);
    app(ProjectPerimeterService::class)->asRecipient($member, function () use ($member): void {
        $role = Role::create(['name' => 'assistant-member'])->givePermissionTo(PermissionEnum::CanUseAi->value);
        assignTestRole($member, $role);
    });

    return $organisation;
}

function newAssistantPerimeterConversation(User $member): string
{
    return app(ProjectPerimeterService::class)->asRecipient($member,
        fn (): string => app(ConversationStore::class)->storeConversation($member->getMorphClass(), $member->id, 'Conversation'));
}

it('keeps history and approvals with the owner and the organisation that created them', function (): void {
    ExcubiaAssistantAgent::fake(['Private answer in A', 'Private answer in B']);
    $member = assistantPerimeterMember();
    $other = assistantPerimeterMember();
    $firstId = $this->actingAs($member)->postJson(route('ai.store'), ['message' => 'Private prompt in A'])
        ->assertOk()->json('conversationId');
    $context = ConversationContext::query()->sole();

    expect($context->organisation_id)->toBe(Organisation::DEFAULT_ID)
        ->and(Str::isUuid($context->public_id, 7))->toBeTrue()
        ->and($context->getAttribute('conversation_id'))->toBe($firstId)
        ->and($context->getAttribute('schema_version'))->toBe(1);
    $activity = Activity::query()->where('event', 'ai_conversation_turn')->sole();
    expect($activity->properties['public_id'])->toBe($context->public_id)
        ->and(json_encode($activity->properties))->not->toContain('Private prompt', 'Private answer');

    $this->actingAs($other)->get(route('ai.show', $firstId))->assertNotFound();
    $this->postJson(route('ai.approvals', $firstId), ['approved' => true])->assertForbidden();
    $this->actingAs($member)->get(route('ai.show', strtoupper($firstId)))->assertNotFound();

    moveAssistantPerimeterMember($member);
    $this->actingAs($member)->get(route('ai.index'))->assertInertia(fn (Assert $page) => $page->has('conversations', 0));
    $this->get(route('ai.show', $firstId))->assertNotFound();
    $this->postJson(route('ai.store'), ['message' => 'Resume in B', 'conversation_id' => $firstId])->assertUnprocessable();
    $this->postJson(route('ai.approvals', $firstId), ['approved' => true])->assertForbidden();
    $this->delete(route('ai.conversations.destroy'), ['ids' => [$firstId]])->assertRedirect();
    $secondId = $this->postJson(route('ai.store'), ['message' => 'Private prompt in B'])
        ->assertOk()->json('conversationId');
    $this->get(route('ai.index'))->assertInertia(fn (Assert $page) => $page->has('conversations', 1)->where('conversations.0.id', $secondId));

    expect(Conversation::query()->whereKey($firstId)->exists())->toBeTrue();
});

it('enforces the perimeter at the decorated SDK binding and does not infer a legacy context', function (): void {
    $member = assistantPerimeterMember();
    $other = assistantPerimeterMember();
    $ownedId = newAssistantPerimeterConversation($member);
    $foreignId = newAssistantPerimeterConversation($other);
    $legacyId = (string) Str::uuid7();
    DB::table('agent_conversations')->insert([
        'id' => $legacyId, 'participant_type' => $member->getMorphClass(), 'participant_id' => $member->id,
        'title' => 'Legacy', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $store = app(ConversationStore::class);
    expect($store)->toBeInstanceOf(PaginatesConversations::class)
        ->toBeInstanceOf(ResolvesPendingApprovals::class)->toBeInstanceOf(VerifiesConversationOwnership::class);
    expect(fn () => $store->getLatestConversationMessages($ownedId, 10))->toThrow(AuthorizationException::class);

    app(ProjectPerimeterService::class)->asRecipient($member, function () use ($store, $member, $other, $ownedId, $foreignId, $legacyId): void {
        $store->storeUserMessage($ownedId, $member->getMorphClass(), $member->id, ExcubiaAssistantAgent::class, new UserMessage('Owner question'));
        expect($store->conversationBelongsTo($ownedId, $member->getMorphClass(), $member->id))->toBeTrue()
            ->and($store->conversationBelongsTo($foreignId, $other->getMorphClass(), $other->id))->toBeFalse()
            ->and($store->latestConversationId($member->getMorphClass(), $member->id, ExcubiaAssistantAgent::class))->toBe($ownedId)
            ->and($store->latestConversationId($other->getMorphClass(), $other->id, ExcubiaAssistantAgent::class))->toBeNull()
            ->and($store->paginateConversationMessages($ownedId)->items())->toHaveCount(1)
            ->and($store->pendingApprovalsFor($ownedId))->toBe([]);

        foreach ([$foreignId, $legacyId] as $unavailableId) {
            expect(fn () => $store->getLatestConversationMessages($unavailableId, 10))->toThrow(AuthorizationException::class)
                ->and(fn () => $store->paginateConversationMessages($unavailableId))->toThrow(AuthorizationException::class)
                ->and(fn () => $store->pendingApprovalsFor($unavailableId))->toThrow(AuthorizationException::class)
                ->and(fn () => $store->storeUserMessage($unavailableId, $member->getMorphClass(), $member->id, ExcubiaAssistantAgent::class, new UserMessage('Wrong chat')))
                ->toThrow(AuthorizationException::class)
                ->and(fn () => $store->storeApprovalResults($unavailableId, []))->toThrow(AuthorizationException::class);
        }

        expect(fn () => $store->storeConversation($other->getMorphClass(), $other->id, 'Foreign'))
            ->toThrow(AuthorizationException::class);
    });

    $this->actingAs($member)->get(route('ai.show', $legacyId))->assertNotFound();
    $this->postJson(route('ai.store'), ['message' => 'Resume old history', 'conversation_id' => $legacyId])->assertUnprocessable();
    expect(ConversationContext::query()->where('conversation_id', $legacyId)->exists())->toBeFalse();
});

it('rolls back the SDK conversation when its context cannot be committed', function (): void {
    $member = assistantPerimeterMember();
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert') && str_contains($query->sql, ConversationContext::TABLE)) {
            throw new RuntimeException('Context write failed');
        }
    });

    expect(fn () => newAssistantPerimeterConversation($member))->toThrow(RuntimeException::class, 'Context write failed')
        ->and(Conversation::query()->count())->toBe(0)
        ->and(ConversationContext::query()->count())->toBe(0);
});

it('reconstructs the queued reply perimeter and clears it when the SDK job finishes', function (): void {
    $queue = Queue::fake([ReplyToAssistantConversationJob::class])->serializeAndRestore();
    ExcubiaAssistantAgent::fake(['Queued reply']);
    $member = assistantPerimeterMember();
    $conversationId = newAssistantPerimeterConversation($member);

    app(ProjectPerimeterService::class)->asRecipient($member, function () use ($member, $conversationId): void {
        (new ExcubiaAssistantAgent($member))->continue($conversationId, as: $member)->queue('Queued question');
    });
    $teamBefore = app(TeamContextContract::class)->currentId();
    $job = $queue->pushed(ReplyToAssistantConversationJob::class)->sole();
    $jobId = $queue->queue->connection('database')->push($job, '', 'assistant-perimeter-test');
    $payload = DB::table('jobs')->where('id', $jobId)->value('payload');
    expect($payload)->not->toContain('Queued question');
    $job->handle();

    expect(ConversationMessage::query()->where('conversation_id', $conversationId)->count())->toBe(2)
        ->and(AccessContext::current())->toBeNull()
        ->and(app(TeamContextContract::class)->currentId())->toBe($teamBefore);
});

it('rejects a serialized queued reply before it reaches the provider when authority changes', function (string $change): void {
    $queue = Queue::fake([ReplyToAssistantConversationJob::class])->serializeAndRestore();
    $member = assistantPerimeterMember();
    $conversationId = newAssistantPerimeterConversation($member);
    app(ProjectPerimeterService::class)->asRecipient($member, function () use ($member, $conversationId): void {
        (new ExcubiaAssistantAgent($member))->continue($conversationId, as: $member)->queue('Queued private question');
    });

    match ($change) {
        'move' => moveAssistantPerimeterMember($member),
        'permission' => app(ProjectPerimeterService::class)->asRecipient($member, fn () => removeTestRole($member, RoleEnum::Admin->value)),
        'deactivation' => $member->forceFill(['is_active' => false])->save(),
        'erasure' => app(DeleteUserAction::class)->execute($member),
    };
    ExcubiaAssistantAgent::fake()->preventStrayPrompts();

    expect(fn () => $queue->pushed(ReplyToAssistantConversationJob::class)->sole()->handle())->toThrow(AuthorizationException::class)
        ->and(ConversationMessage::query()->where('conversation_id', $conversationId)->count())->toBe(0)
        ->and(AccessContext::current())->toBeNull();
    ExcubiaAssistantAgent::assertNeverPrompted();
})->with(['move', 'permission', 'deactivation', 'erasure']);

it('keeps assistant conversations out of the MCP tools even for the key owner', function (): void {
    config(['excubia.mcp_enabled' => true]);
    $member = assistantPerimeterMember();
    $conversationId = newAssistantPerimeterConversation($member);
    $secret = app(CreateApiKeyAction::class)->execute($member, new ApiKeyData('MCP test', [
        ApiKeyScopeEnum::ProjectsRead, ApiKeyScopeEnum::ReportsRead, ApiKeyScopeEnum::ExceptionsRead,
        ApiKeyScopeEnum::FindingsRead, ApiKeyScopeEnum::RuntimeRead,
    ], null));
    $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Authorization' => 'Bearer '.$secret];
    $metadata = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass,
        'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-pest', 'version' => '1.0.0'],
    ];

    $tools = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $metadata]],
        [...$headers, 'Mcp-Method' => 'tools/list'])->assertOk();
    expect(collect($tools->json('result.tools'))->pluck('name')->all())->toEqualCanonicalizing(array_values(array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Read), ['list-alert-mutes'])));
    $resources = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list', 'params' => ['_meta' => $metadata]],
        [...$headers, 'Mcp-Method' => 'resources/list'])->assertOk();
    expect($resources->json('result.resources') ?? [])->toBe([]);
    expect($resources->getContent())->not->toContain($conversationId);
});

it('exports and erases the same stores across organisations without orphaned rows', function (): void {
    ExcubiaAssistantAgent::fake(['Answer A', 'Answer B']);
    $member = assistantPerimeterMember();
    $otherId = newAssistantPerimeterConversation(assistantPerimeterMember());
    $firstId = $this->actingAs($member)->postJson(route('ai.store'), ['message' => 'Question A'])->assertOk()->json('conversationId');
    $secondOrganisation = moveAssistantPerimeterMember($member);
    $secondId = $this->postJson(route('ai.store'), ['message' => 'Question B'])->assertOk()->json('conversationId');
    $document = app(PersonalDataExportService::class)->export($member, 'cli');
    $stores = $document['packages']['excubia'];

    expect(collect($stores[ConversationContext::TABLE]['rows'])->pluck('organisation_id')->all())
        ->toBe([Organisation::DEFAULT_ID, $secondOrganisation->id])
        ->and(collect($stores['agent_conversations']['rows'])->pluck('id')->all())->toBe([$firstId, $secondId])
        ->and(collect($stores['agent_conversation_messages']['rows'])->pluck('basis')->all())->toBe(['provided', 'observed', 'provided', 'observed']);

    app(DeleteUserAction::class)->execute($member);

    expect(ConversationContext::query()->pluck('conversation_id')->all())->toBe([$otherId])
        ->and(Conversation::query()->pluck('id')->all())->toBe([$otherId])
        ->and(ConversationMessage::query()->count())->toBe(0);
});

it('prunes inactive histories in dry-run and live modes even when the assistant is off', function (): void {
    ExcubiaAssistantAgent::fake(['Expired answer', 'Fresh answer']);
    $member = assistantPerimeterMember();
    $this->travel(-3)->days();
    $expiredId = $this->actingAs($member)->postJson(route('ai.store'), ['message' => 'Expired'])->assertOk()->json('conversationId');
    $this->travelBack();
    $freshId = $this->postJson(route('ai.store'), ['message' => 'Fresh'])->assertOk()->json('conversationId');
    cache()->forever('assistant-always-approved:'.$expiredId, ['mute_alert']);
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => false]);
    config(['ai-conversations.retention_days' => null]);
    $this->artisan('ai-conversations:prune')->assertSuccessful();
    expect(Conversation::query()->count())->toBe(2);
    config(['ai-conversations.retention_days' => true]);
    $this->artisan('ai-conversations:prune')->assertFailed();
    expect(Conversation::query()->count())->toBe(2);
    config(['ai-conversations.retention_days' => 2]);

    $this->artisan('ai-conversations:prune', ['--dry-run' => true])->expectsOutputToContain('Would prune 1')->assertSuccessful();
    expect(Conversation::query()->count())->toBe(2);
    $this->artisan('ai-conversations:prune')->expectsOutputToContain('Pruned 1')->assertSuccessful();
    expect(ConversationContext::query()->pluck('conversation_id')->all())->toBe([$freshId])
        ->and(ConversationMessage::query()->where('conversation_id', $expiredId)->exists())->toBeFalse()
        ->and(cache()->has('assistant-always-approved:'.$expiredId))->toBeFalse();
});

it('exports messages only for the subject participant', function (): void {
    $member = assistantPerimeterMember();
    $other = assistantPerimeterMember();
    $conversationId = newAssistantPerimeterConversation($member);
    $store = app(DatabaseConversationStore::class);
    $store->storeUserMessage($conversationId, $member->getMorphClass(), $member->id, ExcubiaAssistantAgent::class, new UserMessage('Owner message'));
    $store->storeUserMessage($conversationId, $other->getMorphClass(), $other->id, ExcubiaAssistantAgent::class, new UserMessage('Foreign participant'));
    $store->storeUserMessage($conversationId, Organisation::class, $member->id, ExcubiaAssistantAgent::class, new UserMessage('Foreign participant type'));
    $store->storeUserMessage((string) Str::uuid7(), $member->getMorphClass(), $member->id, ExcubiaAssistantAgent::class, new UserMessage('Orphaned owner message'));

    $document = app(PersonalDataExportService::class)->export($member, 'cli');
    expect(array_column($document['packages']['excubia']['agent_conversation_messages']['rows'], 'content'))
        ->toBe(['Owner message', 'Orphaned owner message']);
});
