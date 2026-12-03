<?php

declare(strict_types=1);

namespace App\AiConversations;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

/** Removes complete conversation histories for user deletion, privacy erasure and retention. */
final class ConversationLifecycleService
{
    public function __construct(private readonly ConversationPolicy $policy) {}

    /**
     * Removes only selected histories in the member's active perimeter.
     *
     * @param  list<string>  $conversationIds
     */
    public function deleteSelected(User $user, array $conversationIds): int
    {
        $conversationIds = array_values(array_filter($conversationIds, ConversationPolicy::isConversationId(...)));

        return DB::transaction(fn (): int => $this->delete(
            $this->policy->visibleTo($user)->whereKey($conversationIds), $user,
        )['conversations']);
    }

    /**
     * GDPR erasure includes legacy history without organisation attribution and orphan rows
     * left by the old store. Account deactivation already blocks new turns.
     */
    public function erase(string $userId, string $participantType): int
    {
        return DB::transaction(function () use ($userId, $participantType): int {
            $counts = $this->delete(ConversationPolicy::ownedBy($participantType, $userId));
            $counts['messages'] += $this->orphanMessages()
                ->where('participant_type', $participantType)->where('participant_id', $userId)->delete();

            return array_sum($counts);
        });
    }

    public function prune(int $retentionDays, bool $isDryRun): int
    {
        $cutoff = now()->subDays($retentionDays);
        $expired = Conversation::query()->useWritePdo()->where('updated_at', '<', $cutoff);
        $orphanMessages = $this->orphanMessages()->where('updated_at', '<', $cutoff);

        if ($isDryRun) {
            return $expired->count() + $orphanMessages->count();
        }

        $deleted = 0;
        $expired->select('id')->chunkById(250, function (Collection $conversations) use ($expired, &$deleted): void {
            $deleted += DB::transaction(fn (): int => $this->delete((clone $expired)->whereKey($conversations->modelKeys()))['conversations']);
        });
        $orphanMessages->select('id')->chunkById(250, function (Collection $messages) use ($orphanMessages, &$deleted): void {
            $deleted += (clone $orphanMessages)->whereKey($messages->modelKeys())->delete();
        });

        return $deleted;
    }

    /** @return Builder<ConversationMessage> */
    public function orphanMessages(): Builder
    {
        return ConversationMessage::query()->useWritePdo()->whereNotExists(
            Conversation::query()->whereColumn((new Conversation)->getQualifiedKeyName(), (new ConversationMessage)->qualifyColumn('conversation_id')),
        );
    }

    /**
     * @param  Builder<Conversation>  $conversations
     * @return array{conversations: int, contexts: int, messages: int}
     */
    private function delete(Builder $conversations, ?User $actor = null): array
    {
        $conversationIds = $conversations->reorder('id')->lockForUpdate()->pluck('id')->all();
        $contexts = ConversationContext::query()->whereIn('conversation_id', $conversationIds);

        if ($actor !== null) {
            foreach ($contexts->get() as $context) {
                activity('ai')->performedOn($context)->causedBy($actor)->event('ai_conversation_deleted')
                    ->withProperties(['surface' => 'assistant', 'public_id' => $context->public_id, 'status' => 'deleted'])
                    ->log('Assistant conversation deleted');
            }
        }

        $counts = [
            'contexts' => $contexts->count(),
            'messages' => ConversationMessage::query()->whereIn('conversation_id', $conversationIds)->delete(),
            'conversations' => Conversation::query()->whereKey($conversationIds)->delete(),
        ];

        // Remove approvals left in the cache by earlier versions after deletion commits.
        DB::afterCommit(function () use ($conversationIds): void {
            foreach ($conversationIds as $conversationId) {
                Cache::forget('assistant-always-approved:'.$conversationId);
            }
        });

        return $counts;
    }
}
