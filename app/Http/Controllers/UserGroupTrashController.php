<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ForceDeleteUserGroupAction;
use App\Actions\RestoreUserGroupAction;
use App\Http\Requests\ForceDestroyUserGroupRequest;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Restore and permanent-delete soft-deleted user groups from the Groups trash view.
 */
class UserGroupTrashController extends Controller
{
    public function restore(Request $request, string $group, RestoreUserGroupAction $restoreGroup): RedirectResponse
    {
        $userGroup = $this->trashedGroup($request, $group);
        Gate::authorize('restore', $userGroup);
        $restoreGroup->execute($request->user(), $userGroup);

        InertiaFlashToast::flash('success', __('Group restored.'));

        return to_route('groups.index', ['trashed' => 1]);
    }

    public function forceDestroy(
        ForceDestroyUserGroupRequest $request,
        string $group,
        ForceDeleteUserGroupAction $forceDeleteGroup,
    ): RedirectResponse {
        $userGroup = $this->trashedGroup($request, $group);
        Gate::authorize('forceDelete', $userGroup);
        $request->assertConfirmationMatches($userGroup->name);
        $forceDeleteGroup->execute($request->user(), $userGroup);

        InertiaFlashToast::flash('success', __('Group permanently deleted.'));

        return to_route('groups.index', ['trashed' => 1]);
    }

    /**
     * Public UUID only, scoped to the actor's organisation (and instance groups for
     * super-admins). Outside the perimeter returns 404, never 403.
     */
    private function trashedGroup(Request $request, string $value): UserGroup
    {
        $actor = $request->user();
        $group = UserGroup::resolveTrashedForActor(
            $value,
            $actor instanceof User ? $actor : null,
        );

        abort_unless($group instanceof UserGroup, 404);

        return $group;
    }
}
