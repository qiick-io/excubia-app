<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\SidebarProjectsService;
use App\Services\SuperAdminGuardService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Deletes a group; members lose its roles, never the last super-admin. The delete runs through
 * SuperAdminGuardService::guardRoleWrite() over the members, because dropping a group can also
 * turn a mixed holder into an effective super-admin.
 */
class DeleteUserGroupAction
{
    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private WriteResourceGroupAction $groups,
    ) {}

    /**
     * @param  ?User  $actor  the acting user; null only for trusted system writes
     *
     * @throws ValidationException when the group holds the last active super-admin
     * @throws ExclusiveSuperAdminException when an actor who may not manage super-admins would make one
     */
    public function execute(?User $actor, UserGroup $group): void
    {
        try {
            $organisationId = $group->organisation_id;
            $this->superAdminGuard->guardRoleWrite(
                $actor,
                fn (): array => $this->superAdminGuard->lockGroupMemberIds($group),
                function () use ($group, $organisationId): void {
                    $this->groups->delete($group);
                    SidebarProjectsService::forgetAll($organisationId);
                },
                $actor === null ? null : fn () => Gate::forUser($actor)->authorize('delete', $group),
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
