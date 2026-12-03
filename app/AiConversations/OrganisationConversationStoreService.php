<?php

declare(strict_types=1);

namespace App\AiConversations;

use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Connection;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Laravel\Ai\Storage\StoredMessage;
use RuntimeException;
use Throwable;

/**
 * Preserves the SDK store contracts while requiring the app's owner and organisation policy.
 * The decorator resolves the policy at call time because the SDK store is a singleton.
 */
final class OrganisationConversationStoreService implements ConversationStore, PaginatesConversations, ResolvesPendingApprovals, VerifiesConversationOwnership
{
    public function __construct(private readonly DatabaseConversationStore $store) {}

    /** @param class-string<Agent> $agent */
    public function latestConversationId(string $participantType, string|int $participantId, string $agent): ?string
    {
        $member = $this->matchingMember($participantType, $participantId);

        if ($member === null) {
            return null;
        }

        return ConversationMessage::query()->useWritePdo()
            ->whereIn('conversation_id', app(ConversationPolicy::class)->visibleTo($member)->select('id'))
            ->where('agent', $agent)
            ->orderByDesc('id')
            ->value('conversation_id');
    }

    public function conversationBelongsTo(string $conversationId, ?string $participantType, string|int|null $participantId): bool
    {
        $member = $this->matchingMember($participantType, $participantId);

        return $member !== null && app(ConversationPolicy::class)->view($member, $conversationId);
    }

    /** The SDK insert and its context commit together, under the same user lock as erasure. */
    public function storeConversation(?string $participantType, string|int|null $participantId, string $title, ?string $id = null): string
    {
        $member = $this->requireMatchingMember($participantType, $participantId);

        if ($id !== null && ! ConversationPolicy::isConversationId($id)) {
            throw new AuthorizationException;
        }

        return $this->connection()->transaction(function () use ($member, $participantType, $participantId, $title, $id): string {
            $this->lockActiveMember($member);
            $organisationId = app(ConversationPolicy::class)->authorizeTurn($member, null);
            $conversationId = $this->store->storeConversation($participantType, $participantId, $title, $id);
            $now = now()->utc();
            $this->connection()->table(ConversationContext::TABLE)->insert([
                'public_id' => (string) Str::uuid7(),
                'conversation_id' => $conversationId,
                'organisation_id' => $organisationId,
                'metadata' => '{}',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $conversationId;
        });
    }

    /** @param class-string<Agent> $agent */
    public function storeUserMessage(string $conversationId, ?string $participantType, string|int|null $participantId, string $agent, UserMessage $message): string
    {
        return $this->write($this->requireMatchingMember($participantType, $participantId), $conversationId,
            fn (): string => $this->store->storeUserMessage($conversationId, $participantType, $participantId, $agent, $message));
    }

    public function storeAssistantMessage(string $conversationId, ?string $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response, ?Throwable $exception = null): ?string
    {
        $member = $this->requireMatchingMember($participantType, $participantId);

        return $this->write($member, $conversationId, function () use ($conversationId, $participantType, $participantId, $prompt, $response, $exception, $member): ?string {
            // The SDK persists the exception's text. Provider exceptions can contain payloads or credentials.
            $messageId = $this->store->storeAssistantMessage($conversationId, $participantType, $participantId, $prompt, $response,
                $exception === null ? null : new RuntimeException('Assistant turn failed.'));
            $context = ConversationContext::query()->where('conversation_id', $conversationId)->firstOrFail();
            activity('ai')->performedOn($context)->causedBy($member)->event('ai_conversation_turn')
                ->withProperties(['surface' => 'assistant', 'public_id' => $context->public_id, 'status' => match (true) {
                    $exception !== null => 'failed',
                    $response->hasPendingApprovals() => 'paused',
                    default => 'completed',
                }])->log('Assistant conversation turn');

            return $messageId;
        });
    }

    /** @return Collection<int, Message> */
    public function getLatestConversationMessages(string $conversationId, int $limit): Collection
    {
        $this->authorize($conversationId);

        return $this->store->getLatestConversationMessages($conversationId, $limit);
    }

    /** @return CursorPaginator<int, StoredMessage> */
    public function paginateConversationMessages(string $conversationId, int $perPage = 15, string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        $this->authorize($conversationId);

        return $this->store->paginateConversationMessages($conversationId, $perPage, $cursorName, $cursor);
    }

    /** @return list<PendingApproval> */
    public function pendingApprovalsFor(string $conversationId): array
    {
        $this->authorize($conversationId);

        return $this->store->pendingApprovalsFor($conversationId);
    }

    /** @param array<int, ToolResult> $toolResults */
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        $this->write($this->authorize($conversationId), $conversationId,
            fn () => $this->store->storeApprovalResults($conversationId, $toolResults));
    }

    private function authorize(string $conversationId): User
    {
        $policy = app(ConversationPolicy::class);
        $member = $policy->member() ?? throw new AuthorizationException;
        $policy->authorizeTurn($member, $conversationId);

        return $member;
    }

    private function matchingMember(?string $participantType, string|int|null $participantId): ?User
    {
        $member = app(ConversationPolicy::class)->member();

        return $member !== null && $participantType === Conversation::participantType($member)
            && (string) $participantId === (string) Conversation::participantKey($member) ? $member : null;
    }

    private function requireMatchingMember(?string $participantType, string|int|null $participantId): User
    {
        return $this->matchingMember($participantType, $participantId) ?? throw new AuthorizationException;
    }

    private function lockActiveMember(User $member): void
    {
        if (User::query()->whereKey($member->id)->where('is_active', true)->lockForUpdate()->first() === null) {
            throw new AuthorizationException;
        }
    }

    /**
     * Lock the parent before touching messages, which have no SDK foreign key. Deletion also
     * locks the parent and cannot leave a message inserted after the last delete.
     *
     * @template Result
     *
     * @param  Closure(): Result  $write
     * @return Result
     */
    private function write(User $member, string $conversationId, Closure $write): mixed
    {
        if (! ConversationPolicy::isConversationId($conversationId)) {
            throw new AuthorizationException;
        }

        return $this->connection()->transaction(function () use ($member, $conversationId, $write): mixed {
            $this->lockActiveMember($member);

            if (app(ConversationPolicy::class)->visibleTo($member)->whereKey($conversationId)->lockForUpdate()->first() === null) {
                throw new AuthorizationException;
            }

            return $write();
        });
    }

    private function connection(): Connection
    {
        return DB::connection(config('ai.conversations.connection'));
    }
}
