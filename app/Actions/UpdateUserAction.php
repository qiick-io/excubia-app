<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StoreUserRequest;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Services\ErasureOrchestratorService;
use App\Services\SuperAdminGuardService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Updates a dashboard user. A null password keeps the current one; a new one is validated against
 * Password::defaults() and stored as an explicit Argon2id hash.
 *
 * Side effects: deactivating the user deactivates their principal as `offboarded` and revokes
 * their API keys and connected apps. Reactivating restores the member principal only: the
 * credentials' own principals stay retired (qiick/laravel-access PrincipalDirectoryContract),
 * so access needs a new key or connection.
 */
class UpdateUserAction
{
    /** The keys one ID page of a retired-key revocation holds. */
    private const int KEY_PAGE_SIZE = 100;

    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private SyncUserRolesAction $syncRoles,
        private SyncUserGroupMembershipsAction $syncGroups,
        private PrincipalDirectoryContract $principals,
        private ErasureOrchestratorService $erasure,
        private PasswordPolicyService $passwordPolicy,
        private RevokeApiKeyAction $revokeApiKey,
        private RevokeAccountMcpOAuthGrantsAction $revokeOAuth,
        private RevokeRecoveredAccountCredentialsAction $revokeRecoveredCredentials,
    ) {}

    /**
     * The whole update runs through SuperAdminGuardService::guardRoleWrite(): the user is locked,
     * the actor's `update` policy is checked again on the locked state, the instance keeps an
     * active super-admin, and super-admin stands alone.
     *
     * @param  ?User  $actor  the acting user; null only for trusted system writes
     * @param  list<string>  $roles
     * @param  list<int>|null  $groupIds  null keeps current memberships; a list replaces them
     *
     * @throws ValidationException when the password breaks the policy or the change would leave no active super-admin
     * @throws ExclusiveSuperAdminException after rolling back a mixed or unauthorised super-admin
     * @throws AuthorizationException when the actor may no longer update the locked user
     */
    public function execute(?User $actor, User $user, string $firstName, ?string $lastName, string $email, ?string $username, #[\SensitiveParameter] ?string $password, array $roles, bool $isActive, string $timezone = 'UTC', ?array $groupIds = null): User
    {
        $passwordHash = $password === null ? null : $this->passwordPolicy->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username));

        $authorize = function () use ($actor, $user): void {
            // Every attempt starts from the locked row. After a deadlock the model still counts its
            // rolled-back values as saved, and saving it again would write nothing.
            $user->refresh();

            // Never reactivate or rewrite an account whose erasure began.
            if ($this->erasure->isBeingErased($user)) {
                throw new AuthorizationException;
            }

            if ($actor !== null) {
                Gate::forUser($actor)->authorize('update', $user);
            }
        };

        $updatedUser = $this->superAdminGuard->guardRoleWrite($actor, fn (): array => [$user->id], function () use ($actor, $user, $firstName, $lastName, $email, $username, $passwordHash, $roles, $isActive, $timezone, $groupIds): User {
            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'timezone' => $timezone,
                'is_active' => $isActive,
            ]);

            $previousEmail = $user->isDirty('email') ? $user->getRawOriginal('email') : null;

            if ($passwordHash !== null) {
                $user->password = $passwordHash;
            }

            $user->save();
            if (is_string($previousEmail)) {
                $connection = $user->getConnection();
                $connection->table(config()->string('auth.passwords.'.config()->string('fortify.passwords').'.table'))
                    ->whereIn('email', [$previousEmail, $user->email])->delete();
                $connection->afterCommit(fn () => rescue(fn () => Notification::route('mail', $previousEmail)
                    ->notify(new AccountConfirmationChangedNotification(emailChanged: true))));
            }
            $this->syncRoles->execute($user, $roles);

            if ($groupIds !== null) {
                // The policy runs on the groups each step looks at, never the whole inventory.
                $this->syncGroups->execute($user, $groupIds, $actor === null
                    // A trusted system write adds the requested groups and removes none.
                    ? fn (array $ids): array => array_values(array_intersect($ids, $groupIds))
                    : fn (array $ids): array => array_values(array_map(intval(...), StoreUserRequest::assignableGroupsFor($actor, onlyIds: $ids)->modelKeys())));
            }

            // Offboarded, not admin: reactivating the user brings their principal back.
            $principal = $this->principals->forMember($user, $user->organisation_id, isProvisioning: true);

            if (! $isActive) {
                $this->principals->deactivate($principal, DeactivationReasonEnum::Offboarded);
            }

            $this->revokeRetiredApiKeys($user, $actor);

            if ($passwordHash !== null) {
                $this->revokeRecoveredCredentials->revokeKeysAndSessions($user, actor: $actor);
                $user->getConnection()->afterCommit(fn () => $this->revokeRecoveredCredentials->revokeOAuthGrants($user, actor: $actor));
            }

            return $user;
        }, $authorize);

        if (! $isActive && $passwordHash === null) {
            $this->revokeOAuth->execute($user, RevocationReasonEnum::SessionsRevoked, actor: $actor);
        }

        return $updatedUser;
    }

    /**
     * A key whose own principal was retired never works again, so it must not be listed as active.
     * Checked on every save: it also covers keys retired before deactivation revoked them.
     */
    private function revokeRetiredApiKeys(User $user, ?User $actor): void
    {
        $user->apiKeys()
            ->whereNull('revoked_at')
            ->where('credential_kind', '!=', CredentialKindEnum::OauthGrant->value)
            ->whereIn('actor_principal_id', Principal::query()->whereNotNull('deactivated_at')->select('id'))
            // ID pages: a revoked key leaves the filter, so the keyset never skips one.
            ->chunkById(self::KEY_PAGE_SIZE, fn ($apiKeys) => $apiKeys->each(fn (ApiKey $apiKey) => $this->revokeApiKey->execute($apiKey, $actor)));
    }
}
