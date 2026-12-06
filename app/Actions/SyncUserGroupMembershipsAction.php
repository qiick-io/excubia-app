<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Replaces the actor-manageable slice of a user's group memberships.
 *
 * Side effects: each add/remove goes through WriteResourceGroupAction (exclusive
 * super-admin and last-super-admin guards, membership audit). Memberships outside
 * `$assignableGroupIds` stay untouched so Access → Users never strips a group the
 * actor cannot update, and never reaches the package 500/403 path for that remove.
 * Used so the drawer matches the fleet `group_ids` wire shape without dropping the
 * Groups drawer as the place that defines a group's roles.
 */
class SyncUserGroupMembershipsAction
{
    public function __construct(
        private WriteResourceGroupAction $groups,
    ) {}

    /**
     * @param  list<int>  $groupIds  wanted memberships within the assignable set
     * @param  list<int>  $assignableGroupIds  group ids the actor may add or remove
     *
     * @throws ValidationException when a remove would leave the assignable set (defensive;
     *                             unmanageable ids are never removed)
     */
    public function execute(User $user, array $groupIds, array $assignableGroupIds, bool $isProvisioning = false): void
    {
        $assignable = collect($assignableGroupIds)->map(intval(...))->unique()->values();
        $requested = collect($groupIds)->map(intval(...))->unique()->values();
        $current = $user->groups()->pluck('user_groups.id')->map(intval(...));
        $unmanageable = $current->diff($assignable)->values();
        $wantedAssignable = $requested->intersect($assignable)->values();
        $effectiveWanted = $wantedAssignable->merge($unmanageable)->unique()->values();

        foreach ($current->diff($effectiveWanted) as $groupId) {
            if (! $assignable->contains((int) $groupId)) {
                throw ValidationException::withMessages([
                    'group_ids' => __('You cannot remove this user from a group you cannot manage.'),
                ]);
            }

            $group = UserGroup::query()->find($groupId);

            if ($group instanceof UserGroup) {
                $this->groups->removeMember($group, $user);
            }
        }

        foreach ($effectiveWanted->diff($current) as $groupId) {
            $group = UserGroup::query()->findOrFail($groupId);
            $this->groups->addMember($group, $user, isProvisioning: $isProvisioning);
        }
    }
}
