<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Fans out an installation-wide session revocation beyond the administrator's request. */
final class RevokeAllUsersMcpOAuthGrantsJob implements ShouldQueue
{
    use Queueable;

    // Older queued sweeps have no actor.
    public ?int $actorId = null;

    public function __construct(public readonly int $lastUserId, ?int $actorId = null)
    {
        $this->actorId = $actorId;
    }

    public function handle(): void
    {
        foreach (User::query()->useWritePdo()->where('id', '<=', $this->lastUserId)->select('id')->lazyById() as $user) {
            RevokeUserMcpOAuthGrantsJob::dispatch($user->id, RevocationReasonEnum::SessionsRevoked, $this->actorId);
        }
    }
}
