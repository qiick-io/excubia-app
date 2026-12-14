<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Project;
use App\Services\ProjectSetupPromptService;
use Inertia\Inertia;

/**
 * Flashes a project's new push token for one response only, with the URL the project pushes
 * to and a shareable setup prompt that never includes the token. The plain token is never
 * stored: this flash is the only time the user sees it.
 */
trait FlashesPushTokenTrait
{
    private function flashToken(Project $project, string $token): void
    {
        $appUrl = url('/');

        Inertia::flash('pushToken', [
            'project' => $project->name,
            'token' => $token,
            'url' => $appUrl,
            'setup_prompt' => app(ProjectSetupPromptService::class)->forMonitoredProject($project->name, $appUrl),
        ]);
    }
}
