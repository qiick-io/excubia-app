<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertDispatcherService;
use App\Services\ProjectPerimeterService;
use App\Services\SidebarProjectsService;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a project; its push token stops working with it. `project.deleted` (#22) is raised
 * first, while the project row exists. Its scope grants and logo are also retired.
 */
class DeleteProjectAction
{
    public function __construct(
        private AlertDispatcherService $alerts,
        private SaveProjectLogoAction $saveLogo,
        private RetireProjectScopeGrantsAction $grants,
        private ProjectPerimeterService $perimeter,
    ) {}

    public function execute(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project = Project::query()->useWritePdo()->lockForUpdate()->find($project->id);

            if ($project === null) {
                return;
            }

            $viewerIds = User::query()->inOrganisation($project->organisation_id)->where('is_active', true)
                ->sharedLock()->lazyById()
                ->filter(fn (User $user): bool => $this->perimeter->asRecipient($user, fn (): bool => $user->can('view', $project)))
                ->map(fn (User $user): int => $user->id)->values()->all();

            $this->alerts->dispatch(AlertEventEnum::ProjectDeleted, $project, 'project deleted');
            $this->grants->execute($project->organisation_id, 'project', $project->public_id);
            $project->delete();
            // No sidebar keeps listing it from its cache (#432, #663).
            SidebarProjectsService::forgetAll($project->organisation_id);
            $this->storeActivityViewers($project, $viewerIds);
        });

        $this->saveLogo->deleteFile($project);
    }

    /** @param array<int, int> $viewerIds */
    private function storeActivityViewers(Project $project, array $viewerIds): void
    {
        $activityId = Activity::query()->useWritePdo()->where('organisation_id', $project->organisation_id)
            ->where('subject_type', $project->getMorphClass())->where('subject_id', (string) $project->id)
            ->forEvent('deleted')->latest('id')->value('id');

        if ($activityId === null) {
            return;
        }

        foreach (array_chunk($viewerIds, 500) as $chunk) {
            DB::table('deleted_project_activity_viewers')->insert(array_map(
                fn (int $viewerId): array => ['activity_id' => $activityId, 'user_id' => $viewerId],
                $chunk,
            ));
        }
    }
}
