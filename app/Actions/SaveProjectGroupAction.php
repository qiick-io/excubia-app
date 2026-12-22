<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\SuperAdminMutex;

/**
 * Creates or updates a project group and replaces the projects the actor can see. Projects
 * hidden from the actor (admins only) stay in the group untouched, so a non-admin editing a
 * group never drops them. The group change is logged by the model, the projects as
 * `projects_synced`.
 */
class SaveProjectGroupAction
{
    public function __construct(
        private readonly RetireProjectScopeGrantsAction $grants,
        private readonly EffectivePermissionResolverService $permissions,
    ) {}

    /**
     * @param  list<int>  $projectIds  projects visible to the actor (ProjectGroupRequest)
     */
    public function execute(ProjectGroup $projectGroup, ?User $actor, string $name, ?string $description, array $projectIds): ProjectGroup
    {
        return DB::transaction(function () use ($projectGroup, $actor, $name, $description, $projectIds): ProjectGroup {
            SuperAdminMutex::acquire(DB::connection());
            if (! $projectGroup->exists && $actor !== null) {
                $projectGroup->forceFill(['organisation_id' => $actor->organisation_id]);
            }

            $projectGroup->fill(['name' => $name, 'description' => $description])->save();

            $visibleProjectIds = Project::query()->visibleTo($actor)->select('id');
            $eligibleIds = array_values((clone $visibleProjectIds)->whereKey($projectIds)->pluck('id')->map(intval(...))->all());
            if (count($eligibleIds) !== count(array_unique($projectIds))) {
                throw new AuthorizationException;
            }

            $membership = DB::table('project_group_project')->where('project_group_id', $projectGroup->id);
            $currentIds = array_values((clone $membership)->pluck('project_id')->map(intval(...))->all());
            $this->assertMayExpandGrantedScope($projectGroup, $actor, $eligibleIds, $currentIds);
            $membership
                ->whereIn('project_id', $visibleProjectIds)->whereNotIn('project_id', $eligibleIds)->delete();
            $projectGroup->projects()->syncWithoutDetaching($eligibleIds);

            activity()
                ->performedOn($projectGroup)
                ->event('projects_synced')
                ->withProperties(['project_ids' => Project::query()->whereKey($eligibleIds)->orderBy('id')->pluck('public_id')->all()])
                ->log('Project group projects synced');

            return $projectGroup;
        });
    }

    /**
     * Adding a project to an assigned group changes who can access it.
     * The same admins who manage its grants approve that expansion.
     *
     * @param  list<int>  $requested
     * @param  list<int>  $current
     */
    private function assertMayExpandGrantedScope(ProjectGroup $projectGroup, ?User $actor, array $requested, array $current): void
    {
        if ($actor === null || $this->permissions->isAdmin($actor) || array_diff($requested, $current) === []) {
            return;
        }

        if ($projectGroup->hasAccessGrants()) {
            throw new AuthorizationException;
        }
    }

    public function delete(ProjectGroup $projectGroup, User $actor): void
    {
        DB::transaction(function () use ($projectGroup, $actor): void {
            // Authorize while grant writes are locked so a new grant cannot slip in before deletion.
            SuperAdminMutex::acquire(DB::connection(), shouldAdvance: false);
            Gate::forUser($actor)->authorize('delete', $projectGroup);

            $this->grants->execute($projectGroup->organisation_id, 'project-group', $projectGroup->public_id);
            $projectGroup->delete();
        });
    }
}
