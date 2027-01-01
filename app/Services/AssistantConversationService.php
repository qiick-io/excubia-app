<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\CarbonInterface;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Qiick\AiConversations\Services\ConversationAccessService;

/**
 * Reads a user's assistant conversations, stored by `laravel/ai` in `agent_conversations` and
 * `agent_conversation_messages`, within the owner's current organisation.
 */
class AssistantConversationService
{
    public const int MESSAGE_PAGE_SIZE = 50;

    public function __construct(
        private readonly AssistantApprovalService $approvals,
        private readonly ConversationAccessService $access,
    ) {}

    /**
     * @return list<array{id: string, title: string, updated_at: string|null}>
     */
    public function conversationsFor(User $user): array
    {
        return array_values($this->access->visibleTo($user)
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get(['id', 'title', 'updated_at'])
            ->map(fn (Conversation $conversation): array => [
                'id' => (string) $conversation->getKey(),
                'title' => (string) $conversation->getAttribute('title'),
                'updated_at' => $this->iso($conversation->getAttribute('updated_at')),
            ])
            ->all());
    }

    public function belongsTo(string $conversationId, User $user): bool
    {
        return $this->storageId($user, $conversationId) !== null;
    }

    public function storageId(User $user, string $conversationId): ?string
    {
        $key = $this->access->find($user, $conversationId)?->getKey();

        return is_string($key) ? $key : null;
    }

    /**
     * The user and assistant messages of a conversation, oldest first. Tool calls stay on the
     * server, except the write calls the latest turn waits on (#320): the user approves or rejects
     * them under that message (`pending_approvals`).
     *
     * @return array{messages: list<array{id: string, role: string, content: string, is_failed: bool, created_at: string|null, pending_approvals: list<array{id: string, tool: string, arguments: array<string, mixed>, can_approve_always: bool}>}>, olderMessageId: string|null}
     */
    public function messages(User $user, string $conversationId, ?string $before = null): array
    {
        $storageId = $this->storageId($user, $conversationId);

        if ($storageId === null) {
            return ['messages' => [], 'olderMessageId' => null];
        }

        $query = ConversationMessage::query()->useWritePdo()
            ->whereIn('conversation_id', $this->access->visibleTo($user)->whereKey($storageId)->select('id'))
            ->where('participant_type', $user->getMorphClass())
            ->where('participant_id', $user->id)
            ->whereIn('role', ['user', 'assistant']);

        if ($before !== null) {
            $anchor = (clone $query)->whereKey($before)->firstOrFail(['id', 'created_at']);
            $createdAt = $anchor->getRawOriginal('created_at');
            $query->where(fn ($older) => $older->where('created_at', '<', $createdAt)
                ->orWhere(fn ($sameTime) => $sameTime->where('created_at', $createdAt)->where('id', '<', $before)));
        }

        $messages = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::MESSAGE_PAGE_SIZE + 1)
            ->get(['id', 'role', 'content', 'status', 'created_at', 'steps']);
        $latest = $before === null ? $messages->first() : null;
        $page = $messages->take(self::MESSAGE_PAGE_SIZE);

        return [
            'olderMessageId' => $messages->count() > self::MESSAGE_PAGE_SIZE ? (string) $page->last()?->getKey() : null,
            'messages' => array_values($page->reverse()
                ->map(fn (ConversationMessage $message): array => [
                    'id' => (string) $message->getKey(),
                    'role' => (string) $message->getAttribute('role'),
                    'content' => (string) $message->getAttribute('content'),
                    'is_failed' => $message->getAttribute('status')?->value === 'failed',
                    'created_at' => $this->iso($message->getAttribute('created_at')),
                    'pending_approvals' => $message === $latest ? $this->approvals->fromMessage($message) : [],
                ])
                ->all()),
        ];
    }

    private function iso(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : null;
    }
}
