<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Organisation;
use App\Models\Project;
use App\Services\AlertDispatcherService;
use App\Services\SidebarProjectsService;

/**
 * Registers a project and raises `project.created` (#22). The push token is issued separately
 * with RotateProjectTokenAction.
 */
class CreateProjectAction
{
    public function __construct(private AlertDispatcherService $alerts) {}

    public function execute(string $name, string $slug, bool $isEnabled): Project
    {
        $project = new Project(['name' => $name, 'slug' => $slug, 'is_enabled' => $isEnabled]);
        $project->forceFill(['organisation_id' => getPermissionsTeamId() ?? Organisation::DEFAULT_ID])->save();
        SidebarProjectsService::forgetAll($project->organisation_id);
        $this->alerts->dispatch(AlertEventEnum::ProjectCreated, $project, 'project created');

        return $project;
    }
}
