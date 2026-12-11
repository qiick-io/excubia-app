<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AlertEventEnum;
use App\Models\Project;
use App\Services\AlertDispatcherService;
use App\Services\ProjectPerimeterService;
use App\Services\ResourceAccessGovernanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Issues a new push token for a project and replaces the old one. Only the SHA-256 hash is
 * stored (a fast hash is enough for a 40-character random token and lets the push endpoint
 * look the project up by hash). The plain token is returned once and never logged.
 */
class RotateProjectTokenAction
{
    public const TOKEN_PREFIX = 'excubia_';

    public function __construct(
        private readonly PrincipalDirectoryContract $principals,
        private readonly WriteResourceGrantAction $grants,
        private readonly ResourceAccessGovernanceService $governance,
    ) {}

    public function execute(Project $project): string
    {
        $token = self::TOKEN_PREFIX.Str::random(40);

        DB::transaction(function () use ($project, $token): void {
            $lockedProject = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $binding = DB::table('project_push_credentials')->where('project_id', $lockedProject->id);

            if ($binding->exists()) {
                $binding->increment('ceiling_version', extra: ['revoked_at' => null]);
            } else {
                $this->provision($lockedProject);
            }

            $project->forceFill(['push_token_hash' => hash('sha256', $token)])->save();
        });

        activity()->performedOn($project)->event('token_rotated')->log('Push token rotated');
        app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectTokenChanged, $project, 'push token rotated', ['change' => 'rotated']);

        return $token;
    }

    private function provision(Project $project): void
    {
        $boundary = $project->organisation_id;
        $actor = $this->principals->createService('ingest', $boundary, 'Project push actor');
        $ceiling = $this->principals->createService('ceiling', $boundary, 'Project push ceiling');
        $this->governance->withProjectPushApproval($project, function () use ($project, $actor, $ceiling): void {
            foreach ([$actor->id, $ceiling->id] as $principalId) {
                $this->grants->create(new ResourceGrantData(
                    GrantSubjectEnum::Principal,
                    $principalId,
                    $project->organisation_id,
                    ProjectPerimeterService::PROJECT,
                    new ResourceScopeData('project', $project->public_id),
                    'ingest',
                    GrantEffectEnum::Allow,
                    ['excubia.system-project' => ['version' => 1, 'operator' => 'equals', 'value' => false]],
                ), isProvisioning: true);
            }
        });
        DB::table('project_push_credentials')->insert([
            'project_id' => $project->id,
            'organisation_id' => $boundary,
            'actor_principal_id' => $actor->id,
            'ceiling_principal_id' => $ceiling->id,
        ]);
    }
}
