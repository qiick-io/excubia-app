<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertDispatcherService;
use App\Services\ProjectPerimeterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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

    public function execute(Project $project, ?string $confirmation = null): void
    {
        DB::transaction(function () use ($project, $confirmation): void {
            $project = Project::query()->useWritePdo()->lockForUpdate()->find($project->id);

            if ($project === null) {
                return;
            }

            if ($confirmation !== null) {
                Gate::authorize('delete', $project);

                if ($confirmation !== $project->name) {
                    throw ValidationException::withMessages(['confirmation' => __('The typed name does not match.')]);
                }
            }

            $viewerIds = User::query()->inOrganisation($project->organisation_id)->where('is_active', true)
                ->sharedLock()->lazyById()
                ->filter(fn (User $user): bool => $this->perimeter->asRecipient($user, fn (): bool => $user->can('view', $project)))
                ->map(fn (User $user): int => $user->id)->values()->all();

            $this->alerts->dispatch(AlertEventEnum::ProjectDeleted, $project, 'project deleted');
            $this->grants->execute($project->organisation_id, 'project', $project->public_id);
            $project->delete();
            $this->storeActivityViewers($project, $viewerIds);

            DB::afterCommit(fn () => $this->saveLogo->deleteFile($project));
        });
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
