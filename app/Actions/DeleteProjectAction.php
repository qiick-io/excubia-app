<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Project;
use App\Services\AlertDispatcherService;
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
    ) {}

    public function execute(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $this->grants->execute($project->organisation_id, 'project', $project->public_id);
            $this->alerts->dispatch(AlertEventEnum::ProjectDeleted, $project, 'project deleted');
            $project->delete();
        });

        $this->saveLogo->deleteFile($project);
    }
}
