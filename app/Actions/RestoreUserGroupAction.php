<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use App\Services\SuperAdminGuardService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Restores a soft-deleted user group; members regain its roles under the same
 * last-super-admin and RoleGrantService guards as any other group role write.
 */
class RestoreUserGroupAction
{
    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private WriteResourceGroupAction $groups,
    ) {}

    /**
     * @param  ?User  $actor  the acting user; null only for trusted system writes
     *
     * @throws ValidationException when restoring would leave no active super-admin path
     * @throws ExclusiveSuperAdminException when the actor may not manage the group's roles
     */
    public function execute(?User $actor, UserGroup $group): void
    {
        try {
            $this->superAdminGuard->guardRoleWrite(
                $actor,
                fn (): array => $this->superAdminGuard->lockGroupMemberIds($group),
                function () use ($actor, $group): void {
                    if ($actor !== null && ! app(EffectivePermissionResolverService::class)->isAdmin($actor)
                        && $group->projectGroups()->exists()) {
                        throw ValidationException::withMessages(['group' => __('Only admins restore groups that grant project access.')]);
                    }

                    $this->groups->restore($group);
                },
                $actor === null ? null : fn () => Gate::forUser($actor)->authorize('restore', $group),
                'group',
            );
        } catch (LogicException $exception) {
            if ($exception->getMessage() !== 'Resource group change would remove the last active super-admin.') {
                throw $exception;
            }

            throw ValidationException::withMessages(['group' => __('The last active super-admin must stay an active super-admin.')]);
        }
    }
}
