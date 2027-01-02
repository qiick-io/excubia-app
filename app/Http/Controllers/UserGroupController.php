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
use App\Support\InertiaFlashToast;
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

    /** The members and project groups each listed group previews; larger lists are kept on save. */
    public const MEMBER_PREVIEW = 100;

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
            // Capped previews per group; the counts tell the drawer whether a list is complete.
            ->with([
                'roles:id,name',
                'users' => fn ($users) => $users->select(['users.id', 'users.public_id', 'users.first_name', 'users.last_name', 'users.email'])
                    ->orderBy('users.first_name')->orderBy('users.id')->limit(self::MEMBER_PREVIEW),
                'projectGroups' => fn ($projectGroups) => $projectGroups->select(['project_groups.id', 'project_groups.name'])
                    ->orderBy('project_groups.name')->orderBy('project_groups.id')->limit(self::MEMBER_PREVIEW),
            ])
            ->withCount(['users', 'projectGroups'])
            ->withExists(['users as has_actor_member' => fn ($users) => $users->whereKey($actor instanceof User ? $actor->getKey() : 0)])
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
            // The drawer searches the project groups page by page (project-groups.index as JSON).
            'hasProjectGroups' => ProjectGroup::query()->where('organisation_id', $boundary)->exists(),
            'canChangeProjectScope' => $actor instanceof User && app(EffectivePermissionResolverService::class)->isAdmin($actor),
        ]);
    }

    public function store(UserGroupRequest $request, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $boundary = getPermissionsTeamId();
        $this->save($request, (new UserGroup)->forceFill(['organisation_id' => $boundary, 'is_instance' => $boundary === null]), $saveGroup);

        InertiaFlashToast::flash('success', __('Group created.'));

        return to_route('groups.index');
    }

    public function update(UserGroupRequest $request, UserGroup $group, SaveUserGroupAction $saveGroup): RedirectResponse
    {
        $this->save($request, $group, $saveGroup);

        InertiaFlashToast::flash('success', __('Group updated.'));

        return to_route('groups.index');
    }

    public function destroy(Request $request, UserGroup $group, DeleteUserGroupAction $deleteGroup): RedirectResponse
    {
        Gate::authorize('delete', $group);

        $deleteGroup->execute($request->user(), $group);

        InertiaFlashToast::flash('success', __('Group deleted.'));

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
            // A drawer that could not list every member leaves them as they are.
            $request->has('users') ? $request->userIds() : null,
            $request->projectGroupIds(),
        );
    }
}
