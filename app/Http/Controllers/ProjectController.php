<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateProjectAction;
use App\Actions\DeleteProjectAction;
use App\Actions\RotateProjectTokenAction;
use App\Actions\SaveProjectLogoAction;
use App\Actions\UpdateProjectAction;
use App\Data\ProjectListFilterData;
use App\Enums\ProjectVisibilityEnum;
use App\Http\Requests\DestroyProjectRequest;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Services\EffectivePermissionResolverService;
use App\Services\ProjectListService;
use App\Support\InertiaFlashToast;
use App\Traits\FlashesPushTokenTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Project registration (ProjectPolicy). Create and edit happen in a drawer on the list page.
 * A new push token is flashed once as `pushToken` and never stored in plain text; issuing a new
 * one later and revoking it live in ProjectTokenController.
 */
class ProjectController extends Controller
{
    use FlashesPushTokenTrait;

    /**
     * The project list, or as JSON (`expectsJson`) the paginator the registry picker of the
     * project group drawer reads (#252). Each row carries its health, failed checks and open
     * findings (#293), sortable on the server.
     */
    public function index(ListQueryRequest $request, EffectivePermissionResolverService $permissions, ProjectListService $projectList, ?ProjectGroup $projectGroup = null): Response|JsonResponse
    {
        Gate::authorize('viewAny', Project::class);

        if ($projectGroup !== null) {
            Gate::authorize('viewAny', ProjectGroup::class);
        }

        $sort = $request->sortColumn(ProjectListService::SORTABLE_COLUMNS, 'name');
        $direction = $request->sortDirection('asc');

        $filters = ProjectListFilterData::fromQuery($request->query());
        $query = $projectList->filter($projectList->query($request->user(), $projectGroup), $filters);
        $projects = $projectList->sort($request->applySearch($query, ['name', 'slug']), $sort, $direction)
            ->paginate($request->perPage())
            ->withQueryString();

        if ($request->expectsJson()) {
            return ProjectResource::collection($projects)->response($request);
        }

        $canCreate = $request->user()?->can('create', Project::class) === true;

        return Inertia::render('projects/index', [
            'projects' => ProjectResource::collection($projects),
            'filters' => [...$request->filters($sort, $direction), ...(array) $filters],
            'filterOptions' => fn (): array => $projectList->filterOptions($request->user()),
            'projectGroup' => $projectGroup === null ? null : ['id' => $projectGroup->public_id, 'name' => $projectGroup->name],
            // Only admins restrict a project to admins (ProjectPolicy::changeVisibility).
            'canChangeVisibility' => $canCreate && $permissions->isAdmin($request->user()),
            'shouldOpenCreateDrawer' => $projectGroup === null && $canCreate && $request->boolean('create'),
        ]);
    }

    public function store(StoreProjectRequest $request, CreateProjectAction $createProject, RotateProjectTokenAction $rotateToken, SaveProjectLogoAction $saveLogo): RedirectResponse
    {
        $project = $createProject->execute(
            $request->string('name')->trim()->toString(),
            $request->string('slug')->toString(),
            $request->boolean('is_enabled', true),
        );
        $saveLogo->execute($project, $request->logoUpload());

        $this->flashToken($project, $rotateToken->execute($project));
        InertiaFlashToast::flash('success', __('Project created.'));

        return to_route('projects.index');
    }

    public function update(UpdateProjectRequest $request, Project $project, UpdateProjectAction $updateProject, SaveProjectLogoAction $saveLogo): RedirectResponse
    {
        $updateProject->execute(
            $project,
            $request->string('name')->trim()->toString(),
            // A request without the field keeps the state, never turns the project off.
            $request->boolean('is_enabled', $project->is_enabled),
            $request->enum('visibility', ProjectVisibilityEnum::class),
        );
        $saveLogo->execute($project, $request->logoUpload(), $request->boolean('remove_logo'));

        InertiaFlashToast::flash('success', __('Project updated.'));

        return to_route('projects.index');
    }

    public function destroy(DestroyProjectRequest $request, Project $project, DeleteProjectAction $deleteProject): RedirectResponse
    {
        $deleteProject->execute($project, $request->string('confirmation')->toString());

        InertiaFlashToast::flash('success', __('Project deleted.'));

        return to_route('projects.index');
    }
}
