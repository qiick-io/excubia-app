<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Retries failed grants by ID so newly authorized grants are outside the retry. */
final class RetryMcpOAuthGrantRevocationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly string $grantId, public readonly RevocationReasonEnum $reason) {}

    public function handle(GrantStoreContract $grants, RevokeConnectedAppAction $revoke): void
    {
        $grant = $grants->find($this->grantId);
        if ($grant !== null && ! $grant->isRevoked) {
            // A held claim is already disabled and the package's scheduled command finishes it.
            $revoke->revokeAfterAccountSecurityChange($grant, $this->reason);
        }
    }
}
