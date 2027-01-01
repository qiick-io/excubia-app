<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RevokeAccountMcpOAuthGrantsAction;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Repeats an account-wide revocation that could not enumerate or lock the account. */
final class RevokeUserMcpOAuthGrantsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 300;

    // Older queued revocations have no actor.
    public ?int $actorId = null;

    public function __construct(public readonly int $userId, public readonly RevocationReasonEnum $reason, ?int $actorId = null)
    {
        $this->actorId = $actorId;
    }

    public function handle(RevokeAccountMcpOAuthGrantsAction $revoke): void
    {
        $user = User::query()->useWritePdo()->find($this->userId);
        if ($user !== null) {
            $actor = $this->actorId === null ? null : User::query()->useWritePdo()->find($this->actorId);
            $revoke->execute($user, $this->reason, actor: $actor, shouldQueueAccountRetry: false);
        }
    }

    public function failed(): void
    {
        Log::error('MCP OAuth account revocation exhausted its retries.', ['user_id' => $this->userId]);
    }
}
