<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ForceDeleteUserGroupAction;
use App\Actions\RestoreUserGroupAction;
use App\Models\UserGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Restore and permanent-delete soft-deleted user groups from the Groups trash view.
 */
class UserGroupTrashController extends Controller
{
    public function restore(Request $request, string $group, RestoreUserGroupAction $restoreGroup): RedirectResponse
    {
        $userGroup = $this->trashedGroup($group);
        Gate::authorize('restore', $userGroup);
        $restoreGroup->execute($request->user(), $userGroup);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group restored.')]);

        return to_route('groups.index', ['trashed' => 1]);
    }

    public function forceDestroy(Request $request, string $group, ForceDeleteUserGroupAction $forceDeleteGroup): RedirectResponse
    {
        $userGroup = $this->trashedGroup($group);
        Gate::authorize('forceDelete', $userGroup);
        $forceDeleteGroup->execute($request->user(), $userGroup);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group permanently deleted.')]);

        return to_route('groups.index', ['trashed' => 1]);
    }

    private function trashedGroup(string $value): UserGroup
    {
        $query = UserGroup::query()->onlyTrashed();
        $group = $query->where(ctype_digit($value) ? 'id' : 'public_id', $value)->first();

        abort_unless($group instanceof UserGroup, 404);

        return $group;
    }
}
