<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Http\Controllers\UserGroupController;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\TeamContextContract;

/**
 * A user group with its roles, members and project scope (#253) for the admin list and the
 * group drawer.
 *
 * @mixin UserGroup
 */
class UserGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var UserGroup $group */
        $group = $this->resource;
        $actor = $request->user();
        $canUpdate = $this->allows($group, 'update');

        return [
            'id' => $group->public_id,
            'public_id' => $group->public_id,
            'name' => $group->name,
            'slug' => Str::slug($group->name),
            'description' => $group->description,
            'users_count' => $group->users_count,
            'project_groups_count' => $group->project_groups_count,
            // A preview shorter than the count: the drawer leaves that list as it is on save.
            'is_user_list_complete' => $group->users_count <= UserGroupController::MEMBER_PREVIEW,
            'is_project_group_list_complete' => $group->project_groups_count <= UserGroupController::MEMBER_PREVIEW,
            'roles' => $this->whenLoaded('roles', fn (): array => $group->roles->pluck('name', 'id')
                ->map(fn (string $name, int $id): array => ['id' => $id, 'name' => $name])
                ->values()
                ->all(), []),
            'users' => $this->whenLoaded('users', fn (): array => $group->users
                ->map(fn (User $user): array => ['id' => $user->public_id, 'name' => $user->name, 'email' => $user->email])
                ->values()
                ->all(), []),
            'project_groups' => $this->whenLoaded('projectGroups', fn (): array => $group->projectGroups
                ->map(fn (ProjectGroup $projectGroup): array => ['id' => $projectGroup->id, 'name' => $projectGroup->name])
                ->values()
                ->all(), []),
            'can_update' => $canUpdate && ! $group->trashed(),
            'can_delete' => ! $group->trashed() && $this->allows($group, 'delete'),
            'can_restore' => $group->trashed() && Gate::allows('restore', $group)
                && $actor instanceof User
                && (app(EffectivePermissionResolverService::class)->isAdmin($actor)
                    || $group->loadMissing('projectGroups')->projectGroups->isEmpty()),
            'can_force_delete' => $group->trashed() && Gate::allows('forceDelete', $group),
            // Members cannot change the roles of their own group, unless super-admin (#151).
            'can_change_roles' => $canUpdate && ! $group->trashed() && $actor instanceof User
                && (! ($group->has_actor_member ?? $group->users()->whereKey($actor->getKey())->exists()) || app(EffectivePermissionResolverService::class)->isActorSuperAdmin($actor)),
            'deleted_at' => $group->deleted_at?->toIso8601String(),
            'created_at' => $group->created_at?->toIso8601String(),
            'updated_at' => $group->updated_at?->toIso8601String(),
        ];
    }

    private function allows(UserGroup $group, string $ability): bool
    {
        if (! $group->is_instance) {
            return Gate::allows($ability, $group);
        }

        $teams = app(TeamContextContract::class);
        $previousTeam = $teams->currentId();
        $teams->switchTo(null);

        try {
            return Gate::allows($ability, $group);
        } finally {
            $teams->switchTo($previousTeam);
        }
    }
}
