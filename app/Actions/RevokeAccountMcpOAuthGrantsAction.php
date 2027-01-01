<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\RetryMcpOAuthGrantRevocationJob;
use App\Jobs\RevokeUserMcpOAuthGrantsJob;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Exceptions\AccountGrantRevocationException;
use Throwable;

/** Attempts account cleanup immediately and retries failed writes on the affected grants. */
final readonly class RevokeAccountMcpOAuthGrantsAction
{
    public function __construct(private RevokeUserOAuthGrantsAction $revoke) {}

    public function execute(User $user, RevocationReasonEnum $reason, ?User $actor, bool $shouldQueueAccountRetry = true): bool
    {
        try {
            $this->revoke->execute($user, $reason, actor: $actor);

            return true;
        } catch (AccountGrantRevocationException $incomplete) {
            Log::warning('OAuth account revocation did not complete for every grant.');
            foreach ($incomplete->failures as $grantId => $failure) {
                report($failure);
                if ($shouldQueueAccountRetry) {
                    rescue(fn () => RetryMcpOAuthGrantRevocationJob::dispatch($grantId, $reason, $actor?->id));
                } else {
                    RetryMcpOAuthGrantRevocationJob::dispatch($grantId, $reason, $actor?->id);
                }
            }
        } catch (Throwable $failure) {
            if (! $shouldQueueAccountRetry) {
                throw $failure;
            }

            report($failure);
            rescue(fn () => RevokeUserMcpOAuthGrantsJob::dispatch($user->id, $reason, $actor?->id));
        }

        return false;
    }
}
