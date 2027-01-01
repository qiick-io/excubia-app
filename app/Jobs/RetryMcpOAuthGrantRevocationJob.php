<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Retries failed grants by ID so newly authorized grants are outside the retry. */
final class RetryMcpOAuthGrantRevocationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    // Older queued revocations have no actor.
    public ?int $actorId = null;

    public function __construct(public readonly string $grantId, public readonly RevocationReasonEnum $reason, ?int $actorId = null)
    {
        $this->actorId = $actorId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(GrantStoreContract $grants, RevokeConnectedAppAction $revoke): void
    {
        $grant = $grants->find($this->grantId);
        if ($grant !== null && ! $grant->isRevoked) {
            $actor = $this->actorId === null ? null : User::query()->useWritePdo()->find($this->actorId);
            // A held claim is already disabled and the package's scheduled command finishes it.
            $revoke->revokeAfterAccountSecurityChange($grant, $this->reason, actor: $actor);
        }
    }

    public function failed(): void
    {
        Log::error('MCP OAuth grant revocation exhausted its retries.', ['grant_id' => $this->grantId]);
    }
}
