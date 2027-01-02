<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RoleEnum;
use App\Http\Requests\UserGroupRequest;
use App\Models\Organisation;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use App\Services\SuperAdminGuardService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Laravel\AccessContext;
use Spatie\Permission\Models\Role;

/**
 * Creates or updates a group and replaces its roles, members and project scope (#253). The group
 * change is logged by the model; roles, members and scope as `roles_synced`, `members_synced`
 * and `project_groups_synced` activities.
 *
 * The save runs through SuperAdminGuardService::guardRoleWrite() over every member before and
 * after the change (read under the group's lock), so no member ends up with super-admin next to another role and only an
 * actor who may manage super-admins makes someone one.
 */
class SaveUserGroupAction
{
    /** The removed members one ID page of a save holds. */
    private const int MEMBER_PAGE_SIZE = 500;

    public function __construct(
        private SuperAdminGuardService $superAdminGuard,
        private WriteResourceGroupAction $groups,
        private SyncUserGroupProjectGrantsAction $projectGrants,
        private TeamContextContract $teams,
    ) {}

    /**
     * @param  ?User  $actor  the acting user; null only for trusted system writes
     * @param  list<string>  $roles  role names
     * @param  list<int>|null  $userIds  null keeps the group's members
     * @param  list<int>|null  $projectGroupIds  null keeps the group's project scope
     *
     * @throws ValidationException when the change would leave no active super-admin
     * @throws ExclusiveSuperAdminException after rolling back a mixed or unauthorised super-admin
     */
    public function execute(?User $actor, UserGroup $group, string $name, ?string $description, array $roles, ?array $userIds, ?array $projectGroupIds = []): UserGroup
    {
        if (! $group->exists && in_array(RoleEnum::SuperAdmin->value, $roles, true)) {
            $group->forceFill(['organisation_id' => null, 'is_instance' => true]);
        }

        if ($group->is_instance && ($actor === null || ! app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor))) {
            throw new ExclusiveSuperAdminException('Only a super-admin can manage an instance group.');
        }

        $context = app(AccessContext::class);
        $previousTeam = $this->teams->currentId();
        $isExplicitActor = $actor !== null && $context->get() === null;

        if ($isExplicitActor) {
            $context->push(new ActorContextData(ActorKindEnum::WebSession, $actor));
        }

        try {
            if ($previousTeam !== $group->organisation_id) {
                $this->teams->switchTo($group->organisation_id);
            }

            $isNew = ! $group->exists;

            return $this->superAdminGuard->guardRoleWrite(
                $actor,
                fn (): array => [...$this->superAdminGuard->lockGroupMemberIds($group), ...($userIds ?? [])],
                // Every attempt starts from what is stored: after a deadlock the saved model would write nothing.
                fn (): UserGroup => $this->save($actor, $isNew ? $group->replicate() : $group->refresh(), $name, $description, $roles, $userIds, $projectGroupIds),
                match (true) {
                    $actor === null => null,
                    $group->exists => fn () => Gate::forUser($actor)->authorize('update', $group),
                    default => fn () => Gate::forUser($actor)->authorize('create', UserGroup::class),
                },
            );
        } catch (LogicException $exception) {
            if ($exception->getMessage() !== 'Resource group change would remove the last active super-admin.') {
                throw $exception;
            }

            throw ValidationException::withMessages(['roles' => __('The last active super-admin must stay an active super-admin.')]);
        } finally {
            if ($this->teams->currentId() !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }

            if ($isExplicitActor) {
                $context->pop();
            }
        }
    }

    /**
     * @param  list<string>  $roles
     * @param  list<int>|null  $userIds  null keeps the group's members
     * @param  list<int>|null  $projectGroupIds  null keeps the group's project scope
     */
    private function save(?User $actor, UserGroup $group, string $name, ?string $description, array $roles, ?array $userIds, ?array $projectGroupIds): UserGroup
    {
        $group->fill(['name' => $name, 'description' => $description])->save();
        $roleModels = Role::query()->whereIn('name', $roles)->orderBy('name')->get(['id', 'name']);
        $isProvisioning = $actor === null || app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor);
        // Set differences in SQL: only the submitted members are looked up, removals are read in pages.
        $existingMemberIds = $userIds === null || $userIds === [] ? [] : array_map(intval(...), $group->users()->whereIntegerInRaw('users.id', $userIds)->pluck('users.id')->all());
        $newMemberIds = $userIds === null ? [] : array_values(array_diff($userIds, $existingMemberIds));
        $removedMembers = fn () => $group->users()->when($userIds !== null && $userIds !== [], fn ($members) => $members->whereNotIn('users.id', $userIds ?? []));

        if ($actor !== null && ! app(EffectivePermissionResolverService::class)->isAdmin($actor)) {
            // The grant may have changed since request validation, before we locked the group.
            if ($projectGroupIds !== null && ! UserGroupRequest::hasExactProjectGroups($group, array_values(array_unique($projectGroupIds)))) {
                throw ValidationException::withMessages(['project_groups' => __('Only admins change which projects a group sees.')]);
            }

            if ($userIds !== null && $group->projectGroups()->exists() && ($newMemberIds !== [] || $removedMembers()->exists())) {
                throw ValidationException::withMessages(['users' => __('Only admins change membership in groups that grant project access.')]);
            }
        }

        $roleIds = array_values(array_map(intval(...), $roleModels->modelKeys()));
        $this->groups->syncRoles($group, $roleIds, $isProvisioning);

        if ($userIds !== null) {
            $removedMembers()->select('users.*')->chunkById(self::MEMBER_PAGE_SIZE, function ($members) use ($group, $actor): void {
                foreach ($members as $member) {
                    $this->groups->removeMember($group, $member, isProvisioning: $actor === null);
                }
            }, 'users.id', 'id');
        }

        foreach (User::query()->inOrganisation($group->organisation_id ?? $actor->organisation_id ?? Organisation::DEFAULT_ID)
            ->whereKey($newMemberIds)->get() as $member) {
            $this->groups->addMember($group, $member, isProvisioning: $isProvisioning);
        }

        // Pivot syncs fire no Spatie event: drop the resolver's per-request cache.
        app(EffectivePermissionResolver::class)->flush();
        $hasProjectGroupChanges = $projectGroupIds !== null && $this->projectGrants->execute($group, $projectGroupIds, $isProvisioning);

        // Public ids and names only: the activity log never carries numeric row ids (C74).
        if ($userIds !== null) {
            activity()
                ->performedOn($group)
                ->event('members_synced')
                ->withProperties(['user_public_ids' => User::query()->whereKey($userIds)->orderBy('id')->pluck('public_id')->all()])
                ->log('Group members synced');
        }

        activity()
            ->performedOn($group)
            ->event('roles_synced')
            ->withProperties(['role_names' => $roleModels->pluck('name')->values()->all()])
            ->log('Group roles synced');

        if ($hasProjectGroupChanges) {
            activity()
                ->performedOn($group)
                ->event('project_groups_synced')
                ->withProperties(['project_group_names' => ProjectGroup::query()->whereKey($projectGroupIds)->orderBy('name')->pluck('name')->all()])
                ->log('Group project scope synced');
        }

        return $group;
    }
}
