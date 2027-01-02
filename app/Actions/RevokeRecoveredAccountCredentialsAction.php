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
 * Account recovery revokes the person's own API keys, OAuth grants and other sign-ins,
 * so a credential created by whoever held the account before the recovery stops working.
 */
final readonly class RevokeRecoveredAccountCredentialsAction
{
    /** The keys one ID page of a recovery revocation holds. */
    private const int KEY_PAGE_SIZE = 100;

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
    public function revokeKeysAndSessions(User $user, ?User $actor, ?string $keptSessionPublicId = null): void
    {
        DB::transaction(function () use ($user, $keptSessionPublicId, $actor): void {
            $user->apiKeys()
                ->whereNull('revoked_at')
                ->where('credential_kind', CredentialKindEnum::ApiKey->value)
                // ID pages: a revoked key leaves the filter, so the keyset never skips one.
                ->chunkById(self::KEY_PAGE_SIZE, fn ($apiKeys) => $apiKeys->each(fn (ApiKey $apiKey) => $this->revokeApiKey->execute($apiKey, $actor, ApiKeyRevocationReasonEnum::Security)));
            $this->revokeSessions->execute($user->id, exceptPublicId: $keptSessionPublicId);
        });
    }

    /**
     * Call after the recovery committed: a failed grant write is queued for a retry. MCP OAuth
     * accepts only account security reasons here and has no recovery value, so sessions_revoked.
     *
     * @return bool false when an OAuth grant revocation was queued for a retry
     */
    public function revokeOAuthGrants(User $user, ?User $actor): bool
    {
        return $this->revokeOAuth->execute($user, RevocationReasonEnum::SessionsRevoked, actor: $actor);
    }
}
