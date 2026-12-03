<?php

declare(strict_types=1);

namespace App\Services;

use App\AiConversations\ConversationPolicy;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Responses\AgentResponse;
use Qiick\Access\EffectivePermissionResolver;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Rebuilds the verified web perimeter for SDK jobs and serializes turns in an existing chat. */
final class AssistantTurnService
{
    public function __construct(
        private readonly ConversationPolicy $policy,
        private readonly ProjectPerimeterService $perimeter,
        private readonly EffectivePermissionResolver $permissions,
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
        $this->policy->authorizeTurn($member, $conversationId);

        if ($conversationId === null) {
            return $prompt();
        }

        // Allow time for tool execution and persistence after provider I/O. If a tool stalls,
        // the lock still outlives the paused decision, so a replay cannot run the tool again.
        $lockSeconds = max($providerBudgetSeconds, AssistantApprovalService::APPROVAL_LIFETIME_MINUTES * 60) + 60;

        try {
            return Cache::lock('assistant-turn:'.$conversationId, $lockSeconds)->block(0, $prompt);
        } catch (LockTimeoutException) {
            throw new ConflictHttpException('An assistant turn is already running.');
        }
    }
}
