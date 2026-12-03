<?php

declare(strict_types=1);

namespace App\AiConversations;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

/** Exports the stores covered by conversation erasure, including legacy history, for GDPR access and portability. */
final class ConversationExportService
{
    public function __construct(private readonly ConversationLifecycleService $lifecycle) {}

    /**
     * The privacy request covers the owner's data across organisations. Raw tool traces, provider
     * metadata and attachments can contain secrets or data about other people and stay out.
     *
     * @return array<string, array{basis: 'observed', rows: list<array<string, scalar|null>>}>
     */
    public function export(User $user): array
    {
        $participantType = Conversation::participantType($user);
        $participantId = Conversation::participantKey($user);
        $owned = ConversationPolicy::ownedBy($participantType, $participantId);
        $conversationIds = (clone $owned)->select('id');
        $orphanMessages = $this->lifecycle->orphanMessages()->select('id');

        return [
            (new Conversation)->getTable() => ['basis' => 'observed', 'rows' => array_values((clone $owned)
                ->orderBy('id')->get()->map(fn (Conversation $conversation): array => [
                    'id' => (string) $conversation->getKey(),
                    'title' => (string) $conversation->getAttribute('title'),
                    'created_at' => $this->instant($conversation->getAttribute('created_at')),
                    'updated_at' => $this->instant($conversation->getAttribute('updated_at')),
                ])->all())],
            ConversationContext::TABLE => ['basis' => 'observed', 'rows' => array_values(ConversationContext::query()->useWritePdo()
                ->whereIn('conversation_id', $conversationIds)->orderBy('id')->get()->map(fn (ConversationContext $context): array => [
                    'conversation_id' => (string) $context->getAttribute('conversation_id'),
                    'public_id' => $context->public_id,
                    'organisation_id' => $context->organisation_id,
                    'schema_version' => (int) $context->getAttribute('schema_version'),
                    'always_approved_tools' => json_encode($context->getAttribute('metadata')['always_approved_tools'] ?? [], JSON_THROW_ON_ERROR),
                    'created_at' => $this->instant($context->getAttribute('created_at')),
                    'updated_at' => $this->instant($context->getAttribute('updated_at')),
                ])->all())],
            (new ConversationMessage)->getTable() => ['basis' => 'observed', 'rows' => array_values(ConversationMessage::query()->useWritePdo()
                ->where('participant_type', $participantType)->where('participant_id', $participantId)
                ->where(fn (Builder $messages) => $messages->whereIn('conversation_id', $conversationIds)->orWhereIn('id', $orphanMessages))
                ->orderBy('id')->get()->map(fn (ConversationMessage $message): array => [
                    'basis' => $message->getAttribute('role') === 'user' ? 'provided' : 'observed',
                    'conversation_id' => (string) $message->getAttribute('conversation_id'),
                    'role' => (string) $message->getAttribute('role'),
                    'content' => (string) $message->getAttribute('content'),
                    'created_at' => $this->instant($message->getAttribute('created_at')),
                ])->all())],
        ];
    }

    private function instant(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toImmutable()->utc()->toRfc3339String() : null;
    }
}
