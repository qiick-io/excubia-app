<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Replaces a user's group memberships with the given group ids.
 *
 * Side effects: each add/remove goes through WriteResourceGroupAction (exclusive
 * super-admin and last-super-admin guards, membership audit). Used by the admin
 * user drawer so Access → Users matches the fleet `group_ids` wire shape without
 * dropping the Groups drawer as the place that defines a group's roles.
 */
class SyncUserGroupMembershipsAction
{
    public function __construct(
        private WriteResourceGroupAction $groups,
    ) {}

    /**
     * @param  list<int>  $groupIds
     */
    public function execute(User $user, array $groupIds, bool $isProvisioning = false): void
    {
        $wanted = collect($groupIds)->unique()->values();
        $current = $user->groups()->pluck('user_groups.id')->map(intval(...));

        foreach ($current->diff($wanted) as $groupId) {
            $group = UserGroup::query()->find($groupId);

            if ($group instanceof UserGroup) {
                $this->groups->removeMember($group, $user);
            }
        }

        foreach ($wanted->diff($current) as $groupId) {
            $group = UserGroup::query()->findOrFail($groupId);
            $this->groups->addMember($group, $user, isProvisioning: $isProvisioning);
        }
    }
}
