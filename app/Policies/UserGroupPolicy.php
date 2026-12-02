<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\RoleGrantService;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use Qiick\Access\Groups\UserGroup;
use Qiick\Access\Groups\UserGroupPolicy as AccessUserGroupPolicy;

/**
 * Groups are managed with `can-*-groups`, but only groups whose roles the actor could grant
 * (RoleGrantService, #151): a group that carries `super-admin` is managed by super-admins only,
 * one that carries `admin` by admins, so nobody adds members to a role they do not hold or
 * strips it from them.
 */
class UserGroupPolicy extends AccessUserGroupPolicy
{
    protected function permissionFor(string $ability): string
    {
        return match ($ability) {
            'viewAny', 'view' => PermissionEnum::CanShowGroups->value,
            'create' => PermissionEnum::CanCreateGroups->value,
            'update', 'restore' => PermissionEnum::CanEditGroups->value,
            'delete', 'forceDelete' => PermissionEnum::CanDeleteGroups->value,
            default => throw new LogicException('Unregistered group policy ability.'),
        };
    }

    protected function allowsProductRules(Authenticatable $actor, string $ability, ?UserGroup $group): bool
    {
        return $actor instanceof User && ($group === null || in_array($ability, ['viewAny', 'view'], true)
            || app(RoleGrantService::class)->canGrantRoles($actor, array_values($group->roles()->pluck('name')->all())));
    }
}
