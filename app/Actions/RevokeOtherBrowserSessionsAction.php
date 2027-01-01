<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Revokes other sign-ins and records who used the factor-change offer. */
class RevokeOtherBrowserSessionsAction
{
    public function __construct(
        private readonly RevokeBrowserSessionsAction $revoke,
        private readonly RevokeAccountMcpOAuthGrantsAction $revokeOAuth,
    ) {}

    public function execute(int $userId, ?string $currentPublicId): bool
    {
        $actor = DB::transaction(function () use ($userId, $currentPublicId): User {
            $actor = User::query()->findOrFail($userId);
            $revokedCount = $this->revoke->execute($userId, exceptPublicId: $currentPublicId);
            activity('auth')->causedBy($actor)->event(ActivityEventEnum::BrowserSessionsRevoked->value)
                ->withProperties(['revoked_count' => $revokedCount])
                ->log('Other browser sessions revoked');

            return $actor;
        });

        return $this->revokeOAuth->execute($actor, RevocationReasonEnum::SessionsRevoked, actor: $actor);
    }
}
