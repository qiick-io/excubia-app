<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Jobs\RevokeAllUsersMcpOAuthGrantsJob;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Records the administrator and scope alongside a browser session revocation. */
class AdminRevokeBrowserSessionsAction
{
    public function __construct(
        private readonly RevokeBrowserSessionsAction $revoke,
        private readonly RevokeAccountMcpOAuthGrantsAction $revokeOAuth,
    ) {}

    /** Null indicates the installation-wide grant sweep was queued. */
    public function execute(User $administrator, ?User $target): ?bool
    {
        DB::transaction(function () use ($administrator, $target): void {
            $revoked = $target === null
                ? $this->revoke->executeForAllUsers()
                : $this->revoke->execute($target->id);
            $activity = activity('auth')->event(ActivityEventEnum::BrowserSessionsRevoked->value)->causedBy($administrator)
                ->withProperties(['scope' => $target === null ? 'all' : 'user', 'revoked_count' => $revoked]);

            if ($target !== null) {
                $activity->performedOn($target);
            }

            $activity->log('Browser sessions revoked by an administrator');
        });

        if ($target !== null) {
            return $this->revokeOAuth->execute($target, RevocationReasonEnum::SessionsRevoked, actor: $administrator);
        }

        return rescue(function () use ($administrator): ?bool {
            $lastUserId = (int) User::query()->useWritePdo()->max('id');
            RevokeAllUsersMcpOAuthGrantsJob::dispatch($lastUserId, $administrator->id);

            return null;
        }, false);
    }
}
