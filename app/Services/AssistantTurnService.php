<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Policies\AssistantConversationPolicy;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Ai\Responses\AgentResponse;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\AiConversations\Services\ConversationTurnService;

/** Rebuilds the verified web perimeter for SDK jobs and serializes turns in an existing chat. */
final class AssistantTurnService
{
    public function __construct(
        private readonly AssistantConversationPolicy $policy,
        private readonly ProjectPerimeterService $perimeter,
        private readonly EffectivePermissionResolver $permissions,
        private readonly ConversationTurnService $turns,
    ) {}

    /**
     * The queued organisation is a witness, not a grant. Resolve the member and their permissions
     * again, and refuse a turn after deactivation, a move or revocation before prompting.
     *
     * @param  Closure(): AgentResponse  $prompt
     */
    public function run(User $user, ?string $conversationId, ?string $queuedOrganisationId, int $providerBudgetSeconds, Closure $prompt): AgentResponse
    {
        if ($queuedOrganisationId === null) {
            return $this->runInPerimeter($user, $conversationId, $providerBudgetSeconds, $prompt);
        }

        $member = User::query()->useWritePdo()->whereKey($user->id)->where('is_active', true)->first();

        if ($member === null || $member->organisation_id !== $queuedOrganisationId) {
            throw new AuthorizationException('The queued assistant turn is unavailable.');
        }

        $this->permissions->forget($member);

        return $this->perimeter->asRecipient($member, function () use ($member, $conversationId, $queuedOrganisationId, $providerBudgetSeconds, $prompt): AgentResponse {
            if ($this->policy->authorizeTurn($member, $conversationId) !== $queuedOrganisationId) {
                throw new AuthorizationException('The queued assistant turn is unavailable.');
            }

            return $this->runInPerimeter($member, $conversationId, $providerBudgetSeconds, $prompt);
        });
    }

    /** @param Closure(): AgentResponse $prompt */
    private function runInPerimeter(User $member, ?string $conversationId, int $providerBudgetSeconds, Closure $prompt): AgentResponse
    {
        return $this->turns->run($member, $conversationId, $this->leaseSeconds($providerBudgetSeconds), $prompt);
    }

    public function leaseSeconds(int $providerBudgetSeconds): int
    {
        // The lease covers provider I/O and outlives approval eligibility so a stalled tool cannot replay.
        return max($providerBudgetSeconds, AssistantApprovalService::APPROVAL_LIFETIME_MINUTES * 60) + 60;
    }
}
