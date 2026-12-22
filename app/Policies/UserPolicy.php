<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use App\Services\RoleGrantService;
use App\Services\SuperAdminGuardService;

/**
 * Users are managed with `can-*-users`, but only users whose roles the actor could grant
 * (RoleGrantService, #151). Managing a user with scoped project access also requires admin
 * authority, including when a group can restore that access from trash. Only a super-admin
 * manages super-admins. Nobody may delete themselves, and the last active super-admin cannot be deleted.
 */
class UserPolicy
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private RoleGrantService $roleGrants,
        private SuperAdminGuardService $superAdminGuard,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->permissions->hasPermission($actor, PermissionEnum::CanShowUsers->value);
    }

    /**
     * Whether the actor may search users in a picker: user viewers and group editors.
     */
    public function pick(User $actor): bool
    {
        return $this->viewAny($actor)
            || $this->permissions->hasPermission($actor, PermissionEnum::CanCreateGroups->value)
            || $this->permissions->hasPermission($actor, PermissionEnum::CanEditGroups->value);
    }

    public function create(User $actor): bool
    {
        return $this->permissions->hasPermission($actor, PermissionEnum::CanCreateUsers->value);
    }

    public function update(User $actor, User $target): bool
    {
        return $this->permissions->hasPermission($actor, PermissionEnum::CanEditUsers->value) && $this->canTouch($actor, $target);
    }

    public function canRevokeAllBrowserSessions(User $actor): bool
    {
        return $this->permissions->isActorSuperAdmin($actor);
    }

    public function delete(User $actor, User $target): bool
    {
        return $this->permissions->hasPermission($actor, PermissionEnum::CanDeleteUsers->value)
            && $this->canTouch($actor, $target)
            && ! $actor->is($target)
            && ! $this->superAdminGuard->isLastSuperAdmin($target);
    }

    /** Account changes apply in every team, so a team administrator can only alter an account confined to that team. */
    private function canTouch(User $actor, User $target): bool
    {
        if ($this->permissions->isActorSuperAdmin($actor)) {
            return true;
        }

        return User::query()->visibleTo($actor)->whereKey($target->id)
            ->whereDoesntHave('principal', fn ($principal) => $principal->where('organisation_id', '!=', $actor->organisation_id))
            ->exists()
            && $this->roleGrants->isAtOrBelow($actor, $target)
            && ($this->permissions->isAdmin($actor) || ! $target->groups()->withTrashed()->whereHas('projectGroups')->exists());
    }
}
