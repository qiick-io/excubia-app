<?php

declare(strict_types=1);

namespace App\Services;

use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\AgentResponse;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\AiConversations\Services\ConversationAccessService;

/**
 * The approval of the Assistant's write calls (#320), with laravel/ai's own flow as externa-core's
 * chat uses it (`AiPendingApprovals`, `Decisions`): a turn that calls a write tool pauses, its
 * assistant message keeps the pending calls, and the user's decision resumes the turn, which
 * runs or skips the calls.
 *
 * "Always" approves eligible calls for the same conversation. Changes to alert mutes and
 * maintenance windows require approval for every turn. Permissions still apply to every call.
 */
class AssistantApprovalService
{
    public const int APPROVAL_LIFETIME_MINUTES = 15;

    private const array PER_TURN_APPROVAL_TOOLS = ['mute-alert', 'unmute-alert'];

    public function __construct(private readonly ConversationAccessService $access) {}

    /**
     * The calls the conversation's latest turn waits on, as externa-core's
     * `AiPendingApprovals::fromMessage()`, with the tool's TOOLS key as its name.
     *
     * @return list<array{id: string, tool: string, arguments: array<string, mixed>, can_approve_always: bool}>
     */
    private function pendingApprovals(User $user, string $conversationId): array
    {
        $message = ConversationMessage::query()->useWritePdo()
            ->whereIn('conversation_id', $this->access->visibleTo($user)->whereKey($conversationId)->select('id'))
            ->where('participant_type', $user->getMorphClass())
            ->where('participant_id', $user->id)
            ->orderByDesc('id')
            ->first();

        return $message === null ? [] : $this->fromMessage($message);
    }

    /**
     * @return list<array{id: string, tool: string, arguments: array<string, mixed>, can_approve_always: bool}>
     */
    public function fromMessage(ConversationMessage $message): array
    {
        $createdAt = $message->getAttribute('created_at');

        if ($message->getAttribute('role') !== 'assistant' || $message->getAttribute('status') !== MessageStatus::Paused
            || ! $createdAt instanceof CarbonInterface || $createdAt->lte(now()->subMinutes(self::APPROVAL_LIFETIME_MINUTES))) {
            return [];
        }

        $pending = [];

        foreach ($message->tool_calls as $toolCall) {
            if (! is_array($toolCall) || ! PendingApproval::isPending($toolCall)) {
                continue;
            }

            $tool = $this->toolName((string) ($toolCall['name'] ?? ''));
            $pending[] = [
                'id' => (string) ($toolCall['id'] ?? ''),
                'tool' => $tool,
                'arguments' => is_array($toolCall['arguments'] ?? null) ? $toolCall['arguments'] : [],
                'can_approve_always' => $this->canApproveAlways($tool),
            ];
        }

        return $pending;
    }

    /**
     * The TOOLS keys the user approved "always" in this conversation.
     *
     * @return list<string>
     */
    public function alwaysApprovedTools(User $user, string $conversationId): array
    {
        $names = $this->context($user, $conversationId)->first()?->getAttribute('metadata')['always_approved_tools'] ?? [];

        return is_array($names)
            ? array_values(array_filter($names, fn (mixed $name): bool => is_string($name) && $this->canApproveAlways($name)))
            : [];
    }

    /** A replay can answer only explicitly selected calls on the latest unexpired paused turn. */
    public function authorizeDecisions(User $user, ?string $conversationId, Decisions $decisions): void
    {
        $pending = $conversationId === null ? [] : $this->pendingApprovals($user, $conversationId);

        if ($pending === [] || $decisions->all() === [] || array_diff(array_keys($decisions->all()), array_column($pending, 'id')) !== []) {
            throw new AuthorizationException('The assistant approval is unavailable.');
        }
    }

    /**
     * Applies the user's decision to every call the turn waits on and resumes the turn: approved
     * calls run, rejected ones are skipped and the model is told. Logs one `ai_tool_approval`
     * activity per call.
     *
     * @return AgentResponse|null null when the conversation waits on no call
     */
    public function resolve(User $user, string $conversationId, bool $isApproved, bool $isAlways): ?AgentResponse
    {
        $pending = $this->pendingApprovals($user, $conversationId);

        if ($pending === []) {
            return null;
        }

        $isAlways = $isApproved && $isAlways && ! in_array(false, array_column($pending, 'can_approve_always'), true);

        $response = (new ExcubiaAssistantAgent($user))->continue($conversationId, as: $user)
            ->prompt(Decisions::from(array_fill_keys(array_column($pending, 'id'), $isApproved)));

        DB::transaction(function () use ($user, $conversationId, $pending, $isApproved, $isAlways): void {
            $context = $this->context($user, $conversationId)->lockForUpdate()->first();

            if ($context === null) {
                return;
            }

            if ($isAlways) {
                $metadata = $context->metadata ?? [];
                $metadata['always_approved_tools'] = array_values(array_unique([
                    ...($metadata['always_approved_tools'] ?? []),
                    ...array_column($pending, 'tool'),
                ]));
                $context->setAttribute('metadata', $metadata);
                $context->setUpdatedAt(now()->utc());
                $context->save();
            }

            foreach ($pending as $call) {
                activity('ai')->performedOn($context)->causedBy($user)->event('ai_tool_approval')
                    ->withProperties(['surface' => 'assistant', 'public_id' => $context->public_id, 'tool' => $call['tool'], 'decision' => $isApproved ? 'approved' : 'rejected', 'isAlways' => $isAlways])
                    ->log('Assistant tool approval');
            }
        });

        return $response;
    }

    private function canApproveAlways(string $tool): bool
    {
        return isset(ExcubiaAssistantAgent::TOOLS[$tool]) && ! in_array($tool, self::PER_TURN_APPROVAL_TOOLS, true);
    }

    /** @return Builder<ConversationContext> */
    private function context(User $user, string $conversationId): Builder
    {
        return ConversationContext::query()->useWritePdo()
            ->whereIn('conversation_id', $this->access->visibleTo($user)->whereKey($conversationId)->select('id'));
    }

    /**
     * The TOOLS key of a laravel/ai tool name (the class basename, such as `MuteAlertTool`).
     */
    private function toolName(string $classBasename): string
    {
        foreach (ExcubiaAssistantAgent::TOOLS as $name => $class) {
            if (class_basename($class) === $classBasename) {
                return $name;
            }
        }

        return 'unknown';
    }
}
