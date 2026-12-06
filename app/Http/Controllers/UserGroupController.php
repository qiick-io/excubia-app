<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DeleteUserGroupAction;
use App\Actions\SaveUserGroupAction;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UserGroupRequest;
use App\Http\Resources\UserGroupResource;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Admin pages for user groups and their members, behind `can-*-groups` (UserGroupPolicy).
 * Create and edit happen in a drawer on the list page.
 */
class UserGroupController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = ['name', 'created_at', 'updated_at'];

    /**
     * Lists groups with search, sort and pagination, plus the roles the actor may assign and the
     * project groups a group may be scoped to.
     */
    public function index(ListQueryRequest $request): Response
    {
        Gate::authorize('viewAny', UserGroup::class);

        $actor = $request->user();
        $sort = $request->sortColumn(self::SORTABLE_COLUMNS, 'name');
        $direction = $request->sortDirection('asc');

        $isTrashed = $request->boolean('trashed');
        $boundary = $actor instanceof User ? $actor->organisation_id : null;
        $query = UserGroup::query()->where(function ($groups) use ($boundary, $actor): void {
            $groups->forOrganisation($boundary);

            if ($actor instanceof User && app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor)) {
                $groups->orWhere(fn ($instance) => $instance->whereNull('organisation_id')->where('is_instance', true));
            }
        });

        if ($isTrashed) {
            $query->onlyTrashed();
        }

        $groups = $request->applySearch($query, ['name', 'description'])
            ->with(['roles:id,name', 'users:id,first_name,last_name,email', 'projectGroups:id,name'])
            ->withCount('users')
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return Inertia::render('admin/groups/index', [
            'groups' => UserGroupResource::collection($groups),
            'filters' => [
                ...$request->filters($sort, $direction),
                'trashed' => $isTrashed,
            ],
            'roles' => StoreUserRequest::assignableRoleOptionsFor($actor instanceof User ? $actor : null),
            // Only admins change a group's project scope (#253); others see it read-only.
            'projectGroups' => ProjectGroup::query()->where('organisation_id', $boundary)->orderBy('name')->get(['id', 'name'])
                ->map(fn (ProjectGroup $projectGroup): array => ['id' => $projectGroup->id, 'name' => $projectGroup->name])
                ->all(),
            'canChangeProjectScope' => $actor instanceof User && app(EffectivePermissionResolverService::class)->isAdmin($actor),
        ]);
    }

    public function store(UserGroupRequest $request, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $boundary = getPermissionsTeamId();
        $this->save($request, (new UserGroup)->forceFill(['organisation_id' => $boundary, 'is_instance' => $boundary === null]), $saveGroup);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return to_route('groups.index');
    }

    public function update(UserGroupRequest $request, UserGroup $group, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $this->save($request, $group, $saveGroup);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group updated.')]);

        return to_route('groups.index');
    }

    public function destroy(Request $request, UserGroup $group, DeleteUserGroupAction $deleteGroup): RedirectResponse
    {
        Gate::authorize('delete', $group);

        $deleteGroup->execute($request->user(), $group);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return to_route('groups.index');
    }

    private function save(UserGroupRequest $request, UserGroup $group, SaveUserGroupAction $saveGroup): void
    {
        $description = $request->string('description')->trim()->toString();

        $saveGroup->execute(
            $request->user(),
            $group,
            $request->string('name')->toString(),
            $description === '' ? null : $description,
            $request->roles(),
            $request->userIds(),
            $request->projectGroupIds(),
        );
    }
}
