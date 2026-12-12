<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use App\Services\SuperAdminGuardService;
use Illuminate\Validation\ValidationException;
use Qiick\Access\ExclusiveSuperAdmin;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Creates a dashboard user with the given roles. The email counts as verified because an
 * administrator (UI or CLI) created the account.
 * The creation and the roles are logged with the acting user as causer. The roles go through
 * SuperAdminGuardService::guardRoleWrite() (qiick/laravel-access ExclusiveSuperAdmin), so
 * super-admin stands alone and only an actor who may manage super-admins creates one; a refused
 * write leaves no user behind. Every caller (UI, CLI, seeder, first-run setup) gets the password
 * validated against Password::defaults() and stored as an explicit Argon2id hash, because the
 * `hashed` cast would store a hash-shaped value as it is.
 */
class CreateUserAction
{
    public function __construct(
        private SyncUserRolesAction $syncRoles,
        private SyncUserGroupMembershipsAction $syncGroups,
        private SuperAdminGuardService $superAdminGuard,
        private ExclusiveSuperAdmin $exclusiveSuperAdmin,
        private PasswordPolicyService $passwordPolicy,
    ) {}

    /**
     * @param  ?User  $actor  the acting user; null only for trusted system writes (CLI, first admin)
     * @param  list<string>  $roles
     * @param  list<int>  $groupIds
     *
     * @throws ExclusiveSuperAdminException after rolling the creation back
     * @throws ValidationException when the password breaks the policy or the change would leave no active super-admin
     */
    public function execute(?User $actor, string $firstName, ?string $lastName, string $email, ?string $username, #[\SensitiveParameter] string $password, array $roles, bool $isActive = true, string $timezone = 'UTC', array $groupIds = []): User
    {
        $passwordHash = $this->passwordPolicy->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username));

        // The row is inserted only after the guard holds every lock (a retried attempt builds a
        // fresh model), then the roles go through ExclusiveSuperAdmin::write() over it.
        return $this->superAdminGuard->guardRoleWrite($actor, fn (): array => [], function () use ($actor, $firstName, $lastName, $email, $username, $passwordHash, $roles, $isActive, $timezone, $groupIds): User {
            $user = (new User)->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'password' => $passwordHash,
                'timezone' => $timezone,
                'is_active' => $isActive,
                'email_verified_at' => now(),
            ]);
            $user->save();

            return $this->exclusiveSuperAdmin->write($user, function () use ($actor, $user, $roles, $groupIds): User {
                $this->syncRoles->execute($user, $roles);
                $this->syncGroups->execute(
                    $user,
                    $groupIds,
                    $actor === null
                        ? $groupIds
                        : array_map(
                            static fn (array $group): int => $group['id'],
                            StoreUserRequest::assignableGroupOptionsFor($actor),
                        ),
                );

                return $user;
            }, $actor);
        });
    }
}
