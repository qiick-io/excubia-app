<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Account recovery (a password reset by email link or a factor restored with a recovery code)
 * revokes the person's own API keys, OAuth grants and other sign-ins, so a credential created
 * by whoever held the account before the recovery stops working.
 */
final readonly class RevokeRecoveredAccountCredentialsAction
{
    public function __construct(
        private RevokeApiKeyAction $revokeApiKey,
        private RevokeBrowserSessionsAction $revokeSessions,
        private RevokeAccountMcpOAuthGrantsAction $revokeOAuth,
    ) {}

    /**
     * Call inside the recovery's own transaction, so a failed revocation rolls the recovery back.
     *
     * @param  string|null  $keptSessionPublicId  the recovering browser's sign-in; null ends every sign-in
     */
    public function revokeKeysAndSessions(User $user, ?string $keptSessionPublicId = null): void
    {
        DB::transaction(function () use ($user, $keptSessionPublicId): void {
            $user->apiKeys()
                ->whereNull('revoked_at')
                ->where('credential_kind', CredentialKindEnum::ApiKey->value)
                ->get()
                ->each(fn (ApiKey $apiKey) => $this->revokeApiKey->execute($apiKey, $user, ApiKeyRevocationReasonEnum::Security));
            $this->revokeSessions->execute($user->id, exceptPublicId: $keptSessionPublicId);
        });
    }

    /**
     * Call after the recovery committed: a failed grant write is queued for a retry. MCP OAuth
     * accepts only account security reasons here and has no recovery value, so sessions_revoked.
     *
     * @return bool false when an OAuth grant revocation was queued for a retry
     */
    public function revokeOAuthGrants(User $user): bool
    {
        return $this->revokeOAuth->execute($user, RevocationReasonEnum::SessionsRevoked);
    }
}
