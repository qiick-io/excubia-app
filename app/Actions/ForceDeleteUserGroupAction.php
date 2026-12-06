<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Permanently deletes a soft-deleted user group (and its resource grants) after
 * `UserGroupPolicy::forceDelete`. Live memberships must already be gone via soft-delete.
 */
class ForceDeleteUserGroupAction
{
    public function __construct(
        private WriteResourceGroupAction $groups,
    ) {}

    /**
     * @param  ?User  $actor  the acting user; null only for trusted system writes
     */
    public function execute(?User $actor, UserGroup $group): void
    {
        if ($actor !== null) {
            Gate::forUser($actor)->authorize('forceDelete', $group);
        }

        $this->groups->forceDelete($group);
    }
}
