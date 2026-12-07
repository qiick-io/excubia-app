<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Data\PerimeterActorData;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceAttributeData;
use Qiick\Access\Data\ResourceCredentialWitnessData;
use Qiick\Access\Data\ResourceRelationData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Data\ResourceSourceData;
use Qiick\Access\Data\ResourceTypeData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\ResourceRegistryService;

/**
 * Registers the project's resource vocabulary and translates verified product identities
 * into Access actors. Never accepts an audience, boundary or principal from request input.
 */
class ProjectPerimeterService implements PerimeterActorResolverContract
{
    public const string PROJECT = 'excubia.project';

    public const string MCP = 'excubia.mcp';

    public const string VISIBILITY_BUNDLE = 'excubia.visible-project';

    public const array PROJECT_ACTIONS = ['read', 'update', 'delete', 'manage-exceptions', 'manage-findings', 'manage-alerts', 'refresh'];

    private ?User $member = null;

    private ?ApiKey $credential = null;

    private ?PerimeterActorData $internalActor = null;

    public static function registry(): ResourceRegistryService
    {
        return new ResourceRegistryService(
            [
                new ResourceTypeData(
                    self::PROJECT,
                    'projects',
                    'id',
                    'organisation_id',
                    [...self::PROJECT_ACTIONS, 'ingest', 'maintain'],
                    bundles: [self::VISIBILITY_BUNDLE.'@1' => self::PROJECT_ACTIONS],
                    scopes: [
                        'project' => 'public_id',
                        'project-group' => new ResourceRelationData('excubia_project_group_scopes', 'project_id', 'project_group_public_id', 'organisation_id'),
                    ],
                    attributes: [
                        'excubia.visibility' => new ResourceAttributeData('visibility', 'text', ['equals']),
                        'excubia.system-project' => new ResourceAttributeData('is_system', 'boolean', ['equals']),
                    ],
                ),
                new ResourceTypeData(self::MCP, 'organisations', 'id', 'id', ['read', 'write']),
            ],
            sources: [
                'excubia.baseline' => new ResourceSourceData,
                'excubia.project-group' => new ResourceSourceData,
            ],
            audiences: ['excubia.member', 'excubia.super-admin', 'excubia.api-key', 'excubia.scheduler'],
            ownerRequiredTypes: ['service'],
        );
    }

    /**
     * The semijoin stays inside Laravel's grouped scope and precedes pagination and aggregates.
     *
     * @param  Builder<Project>  $projects
     */
    public function constrain(Builder $projects, ?User $member, string $action = 'read'): void
    {
        if ($member !== null && AccessContext::current()?->isApiActor() !== true) {
            $principal = $member->principal()->useWritePdo()->first(['id', 'organisation_id']);

            if ($principal?->organisation_id === null) {
                $projects->whereRaw('1 = 0');

                return;
            }

            $this->asInternalActor(new PerimeterActorData(
                $principal->id, $principal->organisation_id, 'web', audiences: $this->memberAudiences($member),
            ), fn () => $this->apply($projects, $principal->organisation_id, $action));

            return;
        }

        $organisationId = $member?->organisation_id;
        $this->asMember($member, fn () => $this->apply($projects, $organisationId, $action));
    }

    /** @return Builder<Project> */
    public function scheduledProjects(string $organisationId = Organisation::DEFAULT_ID): Builder
    {
        $principal = Principal::query()->useWritePdo()->where('organisation_id', $organisationId)
            ->where('type', 'scheduler')->first();
        $projects = Project::query();

        if ($principal === null) {
            return $projects->whereRaw('1 = 0');
        }

        return $this->asInternalActor(new PerimeterActorData(
            $principal->id, $organisationId, 'web', audiences: ['excubia.scheduler'],
        ), fn () => $this->apply($projects, $organisationId, 'maintain'));
    }

    /** Resolve a push token through the project-only actor and live ceiling. */
    public function ingestProject(#[\SensitiveParameter] ?string $token): ?Project
    {
        if ($token === null) {
            return null;
        }

        $hash = hash('sha256', $token);
        $credential = DB::table('project_push_credentials')->useWritePdo()
            ->join('projects', 'projects.id', '=', 'project_push_credentials.project_id')
            ->whereColumn('projects.organisation_id', 'project_push_credentials.organisation_id')
            ->where('projects.push_token_hash', $hash)->whereNull('project_push_credentials.revoked_at')
            ->first(['project_push_credentials.*']);

        if ($credential === null) {
            return null;
        }

        $actor = new PerimeterActorData(
            (string) $credential->actor_principal_id,
            (string) $credential->organisation_id,
            'web',
            (string) $credential->ceiling_principal_id,
            isCredential: true,
            localCredential: new ResourceCredentialWitnessData(
                'project_push_credentials',
                (int) $credential->project_id,
                (int) $credential->ceiling_version,
                idColumn: 'project_id',
            ),
        );

        return $this->asInternalActor($actor, fn () => $this->apply(
            Project::query()->whereKey($credential->project_id)->where('push_token_hash', $hash),
            $actor->organisationId,
            'ingest',
        )->first());
    }

    /**
     * The same authorization SQL filters whenever a caller adds its own predicates.
     *
     * @param  Builder<Project>  $projects
     * @return Builder<Project>
     */
    private function apply(Builder $projects, ?string $organisationId, string $action): Builder
    {
        $request = new PerimeterRequestData(self::PROJECT, $action, $organisationId, new ResourceScopeData('boundary'));
        $authorized = app(PerimeterEvaluatorService::class)->constraintFor($request)->query()
            ->select('access_authorized.record_key');

        // Project IDs are unique across organisations. The explicit boundary predicate lets
        // MySQL use the organisation/slug and organisation/name indexes on route and list reads.
        return $projects->useWritePdo()
            ->where('projects.organisation_id', $organisationId)
            ->whereIn('projects.id', $authorized);
    }

    public function canAccessProject(User $member, Project $project, string $action): bool
    {
        return Project::query()->whereKey($project->getKey())
            ->tap(fn (Builder $projects) => $this->constrain($projects, $member, $action))->exists();
    }

    /**
     * Deliveries are authorized against the intended recipient's own fresh
     * perimeter, independently of the actor that originally queued them.
     *
     * @template Result
     *
     * @param  Closure(): Result  $authorize
     * @return Result
     */
    public function asRecipient(User $recipient, Closure $authorize): mixed
    {
        $context = app(AccessContext::class);
        $teams = app(TeamContextContract::class);
        $previousTeam = $teams->currentId();
        $membership = $recipient->organisation_id;
        $previousGuard = Auth::getDefaultDriver();
        $context->push(new ActorContextData(ActorKindEnum::WebSession, $recipient));

        try {
            Auth::shouldUse('web');

            if ($membership !== $previousTeam) {
                $teams->switchTo($membership);
            }

            return $authorize();
        } finally {
            if ($teams->currentId() !== $previousTeam) {
                $teams->switchTo($previousTeam);
            }

            Auth::shouldUse($previousGuard);
            $context->pop();
        }
    }

    /**
     * A key can open the organisation's MCP endpoint even when its project result set is empty.
     * Individual project results are independently intersected with the same credential lane.
     */
    public function allowsMcp(ApiKey $key, bool $isWrite): bool
    {
        $boundary = $key->organisation_id;

        if ($boundary === null) {
            return false;
        }

        $previousKey = $this->credential;
        $this->credential = $key;

        try {
            $request = new PerimeterRequestData(self::MCP, $isWrite ? 'write' : 'read', $boundary, new ResourceScopeData('boundary'));

            return app(PerimeterEvaluatorService::class)->allows($request, $boundary);
        } finally {
            $this->credential = $previousKey;
        }
    }

    public function resolve(PerimeterRequestData $request): ?PerimeterActorData
    {
        if ($this->internalActor !== null) {
            return $this->internalActor;
        }

        $actor = AccessContext::current();
        $member = $this->member ?? $actor->user ?? auth()->user();
        $key = $this->credential;

        if ($key === null && $actor?->isApiActor()) {
            $key = $actor->credentialUuid === null ? null : ApiKey::query()->useWritePdo()->where('public_id', $actor->credentialUuid)->first();

            if ($key === null || ! $member instanceof User || $key->owner_id !== $member->id) {
                return null;
            }
        }

        if ($key !== null) {
            return $this->credentialActor($request, $key);
        }

        if (! $member instanceof User || $request->organisationId !== $member->organisation_id) {
            return null;
        }

        $principal = $member->principal()->useWritePdo()->where('organisation_id', $request->organisationId)->first();

        return $principal === null ? null : new PerimeterActorData(
            $principal->id,
            $principal->organisation_id,
            'web',
            audiences: $this->memberAudiences($member),
        );
    }

    private function credentialActor(PerimeterRequestData $request, ApiKey $key): ?PerimeterActorData
    {
        $owner = $key->owner()->useWritePdo()->first();

        // The authenticated route or MCP tool checks the resource scope. Here the
        // credential witness and grant restrict the records that operation can reach.
        if ($owner === null || $request->organisationId === null || $key->organisation_id !== $request->organisationId
            || $owner->organisation_id !== $request->organisationId || $key->ceiling_principal_id === null
            || $key->actor_principal_id === null || ! $key->isActive()) {
            return null;
        }

        $subject = Principal::query()->useWritePdo()->find($key->actor_principal_id);

        if ($subject === null || $subject->type !== 'service' || $subject->owner_principal_id !== $key->owner_principal_id) {
            return null;
        }

        return new PerimeterActorData(
            $subject->id,
            $request->organisationId,
            'web',
            $key->ceiling_principal_id,
            isCredential: true,
            isDelegated: true,
            audiences: ['excubia.api-key'],
            localCredential: new ResourceCredentialWitnessData('api_keys', $key->public_id, $key->ceiling_version),
            // Protected super-admin project visibility applies to signed-in web sessions.
            ownerAudiences: ['excubia.member'],
        );
    }

    /** @return list<string> */
    private function memberAudiences(User $member): array
    {
        $audiences = ['excubia.member'];

        if (app(EffectivePermissionResolver::class)->isSuperAdmin($member)) {
            $audiences[] = 'excubia.super-admin';
        }

        return $audiences;
    }

    /** @template Result
     * @param  Closure(): Result  $work
     * @return Result
     */
    private function asMember(?User $member, Closure $work): mixed
    {
        $previousMember = $this->member;
        $this->member = $member;

        try {
            return $work();
        } finally {
            $this->member = $previousMember;
        }
    }

    /** @template Result
     * @param  Closure(): Result  $work
     * @return Result
     */
    private function asInternalActor(PerimeterActorData $actor, Closure $work): mixed
    {
        $previousActor = $this->internalActor;
        $this->internalActor = $actor;

        try {
            return $work();
        } finally {
            $this->internalActor = $previousActor;
        }
    }
}
