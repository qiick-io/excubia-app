<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use App\Services\ErasureOrchestratorService;
use App\Services\SuperAdminGuardService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Updates a dashboard user. A null password keeps the current one; a new one is validated against
 * Password::defaults() and stored as an explicit Argon2id hash.
 *
 * Side effects: deactivating the user deactivates their principal as `offboarded` (their API keys
 * stop working). Reactivating restores the member principal; retired credential profiles
 * require a new issuance (qiick/laravel-access PrincipalDirectoryContract).
 */
class UpdateUserAction
{
    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private SyncUserRolesAction $syncRoles,
        private SyncUserGroupMembershipsAction $syncGroups,
        private PrincipalDirectoryContract $principals,
        private ErasureOrchestratorService $erasure,
        private PasswordPolicyService $passwordPolicy,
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
            // Never reactivate or rewrite an account whose erasure began.
            if ($this->erasure->isBeingErased($user)) {
                throw new AuthorizationException;
            }

            if ($actor !== null) {
                Gate::forUser($actor)->authorize('update', $user);
            }
        };

        return $this->superAdminGuard->guardRoleWrite($actor, fn (): array => [$user->id], function () use ($actor, $user, $firstName, $lastName, $email, $username, $passwordHash, $roles, $isActive, $timezone, $groupIds): User {
            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'timezone' => $timezone,
                'is_active' => $isActive,
            ]);

            if ($passwordHash !== null) {
                $user->password = $passwordHash;
            }

            $user->save();
            $this->syncRoles->execute($user, $roles);

            if ($groupIds !== null) {
                $assignableGroupIds = $actor === null
                    ? $groupIds
                    : array_map(
                        static fn (array $group): int => $group['id'],
                        StoreUserRequest::assignableGroupOptionsFor($actor),
                    );
                $this->syncGroups->execute($user, $groupIds, $assignableGroupIds);
            }

            // Offboarded, not admin: reactivating the user brings their principal (and keys) back.
            $principal = $this->principals->forMember($user, $user->organisation_id, isProvisioning: true);

            if (! $isActive) {
                $this->principals->deactivate($principal, DeactivationReasonEnum::Offboarded);
            }

            return $user;
        }, $authorize);
    }
}
