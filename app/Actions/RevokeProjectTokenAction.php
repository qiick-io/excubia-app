<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Project;
use App\Services\AlertDispatcherService;
use Illuminate\Support\Facades\DB;

/**
 * Revokes a project's push token: pushes are rejected until a new token is issued.
 */
class RevokeProjectTokenAction
{
    public function execute(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $project->forceFill(['push_token_hash' => null])->save();
            DB::table('project_push_credentials')->where('project_id', $project->id)
                ->increment('ceiling_version', extra: ['revoked_at' => now()]);
        });

        activity()->performedOn($project)->event('token_revoked')->log('Push token revoked');
        app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectTokenChanged, $project, 'push token revoked', ['change' => 'revoked']);
    }
}
