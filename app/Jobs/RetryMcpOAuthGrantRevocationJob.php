<?php

declare(strict_types=1);

namespace App\Jobs;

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

    public function __construct(public readonly string $grantId, public readonly RevocationReasonEnum $reason) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(GrantStoreContract $grants, RevokeConnectedAppAction $revoke): void
    {
        $grant = $grants->find($this->grantId);
        if ($grant !== null && ! $grant->isRevoked) {
            // A held claim is already disabled and the package's scheduled command finishes it.
            $revoke->revokeAfterAccountSecurityChange($grant, $this->reason);
        }
    }

    public function failed(): void
    {
        Log::error('MCP OAuth grant revocation exhausted its retries.', ['grant_id' => $this->grantId]);
    }
}
