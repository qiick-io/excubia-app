<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\RetryMcpOAuthGrantRevocationJob;
use App\Models\User;
use Qiick\McpOAuth\Actions\RevokeUserOAuthGrantsAction;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Exceptions\AccountGrantRevocationException;
use Throwable;

/** Attempts account cleanup immediately and retries failed writes on the affected grants. */
final readonly class RevokeAccountMcpOAuthGrantsAction
{
    public function __construct(private RevokeUserOAuthGrantsAction $revoke) {}

    public function execute(User $user, RevocationReasonEnum $reason): bool
    {
        try {
            $this->revoke->execute($user, $reason);

            return true;
        } catch (AccountGrantRevocationException $incomplete) {
            report($incomplete);
            foreach ($incomplete->failures as $grantId => $failure) {
                report($failure);
                rescue(fn () => RetryMcpOAuthGrantRevocationJob::dispatch($grantId, $reason));
            }
        } catch (Throwable $failure) {
            report($failure);
        }

        return false;
    }
}
