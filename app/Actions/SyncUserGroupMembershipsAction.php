<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use Closure;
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

    /** The user's memberships one ID page of the removal scan holds. */
    private const int MEMBERSHIP_PAGE_SIZE = 200;

    /**
     * The user's memberships are never read whole: the requested groups are looked up, and the
     * removals are found in ID pages, each page checked against `$assignableAmong`.
     *
     * @param  list<int>  $groupIds  wanted memberships within the assignable set
     * @param  Closure(list<int>): list<int>  $assignableAmong  the given group ids the actor may add or remove
     *
     * @throws ValidationException when a requested new membership is outside the live assignable set
     */
    public function execute(User $user, array $groupIds, Closure $assignableAmong, bool $isProvisioning = false): void
    {
        $requested = array_values(array_unique(array_map(intval(...), $groupIds)));
        $assignableRequested = $requested === [] ? [] : $assignableAmong($requested);
        $outside = array_values(array_diff($requested, $assignableRequested));
        $current = $requested === [] ? [] : array_map(intval(...), $user->groups()->whereIntegerInRaw('user_groups.id', $requested)->pluck('user_groups.id')->all());

        if (array_diff($outside, $current) !== []) {
            throw ValidationException::withMessages([
                'group_ids' => __('You cannot assign this user to a group you cannot manage.'),
            ]);
        }

        // Memberships not requested go when the actor manages them; the others stay.
        $user->groups()->when($requested !== [], fn ($groups) => $groups->whereNotIn('user_groups.id', $requested))
            ->select('user_groups.*')
            ->chunkById(self::MEMBERSHIP_PAGE_SIZE, function ($groups) use ($user, $assignableAmong): void {
                $removable = array_flip($assignableAmong(array_values(array_map(intval(...), $groups->modelKeys()))));

                foreach ($groups as $group) {
                    if (isset($removable[$group->id])) {
                        $this->groups->removeMember($group, $user);
                    }
                }
            }, 'user_groups.id', 'id');

        foreach (array_diff($assignableRequested, $current) as $groupId) {
            $group = UserGroup::query()->findOrFail($groupId);
            $this->groups->addMember($group, $user, isProvisioning: $isProvisioning);
        }
    }
}
