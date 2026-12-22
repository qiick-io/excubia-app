<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\ApiKey;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\UserGroupWriteBoundaryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Passkeys\Passkey;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Rechecks the existing action policies while resolving the browser's opaque reference. */
final readonly class StepUpAuthorizationService
{
    public function __construct(private McpOAuthGrantService $grants, private ConnectedAppsService $connected, private UserGroupWriteBoundaryService $groupBoundary) {}

    /** @return array<string, int|string> */
    public function targets(Request $request): array
    {
        $targets = [];
        foreach ($request->route()?->parameters() ?? [] as $key => $value) {
            $identifier = $value instanceof Model ? $value->getKey() : $value;

            if (is_int($identifier) || is_string($identifier)) {
                $targets[$key] = $identifier;
            }
        }

        return $targets;
    }

    /** @param array<string, int|string> $targets */
    public function allows(string $purpose, User $actor, array $targets, bool $isExecution = false): bool
    {
        $gate = Gate::forUser($actor);
        [$ability, $subject] = match ($purpose) {
            'users.store' => ['create', User::class],
            'users.update', 'users.password-reset', 'users.revoke-browser-sessions' => ['update', User::query()->find($targets['user'] ?? 0)],
            'users.destroy' => ['delete', User::query()->find($targets['user'] ?? 0)],
            'users.revoke-all-browser-sessions' => ['canRevokeAllBrowserSessions', User::class],
            'groups.store' => ['create', UserGroup::class],
            'groups.update' => ['update', UserGroup::query()->find($targets['group'] ?? 0)],
            'groups.destroy' => ['delete', UserGroup::query()->find($targets['group'] ?? 0)],
            'groups.restore' => ['restore', UserGroup::resolveTrashedForActor((string) ($targets['group'] ?? ''), $actor)],
            'groups.force-destroy' => ['forceDelete', UserGroup::resolveTrashedForActor((string) ($targets['group'] ?? ''), $actor)],
            'roles.store' => ['create', Role::class],
            'roles.update' => ['update', Role::query()->find($targets['role'] ?? 0)],
            'roles.destroy' => ['delete', Role::query()->find($targets['role'] ?? 0)],
            'permissions.sync' => ['sync', Permission::class],
            'projects.store' => ['create', Project::class],
            'projects.destroy' => ['delete', Project::query()->find($targets['project'] ?? 0)],
            'projects.update' => ['changeVisibility', Project::query()->find($targets['project'] ?? 0)],
            'project-groups.update' => ['update', ProjectGroup::query()->find($targets['project_group'] ?? 0)],
            'project-groups.destroy' => ['delete', ProjectGroup::query()->find($targets['project_group'] ?? 0)],
            'projects.token.rotate', 'projects.token.revoke' => ['manageToken', Project::query()->find($targets['project'] ?? 0)],
            'project.update', 'project.security.update', 'ai-settings.update', 'ai-tools.update',
            'project.integrations.mcp-oauth.update', 'project.integrations.mcp-oauth.cimd.update',
            'project.integrations.update', 'project.integrations.webhook-secret', 'project.integrations.webhook-enable' => ['update', Setting::class],
            'api-keys.rotate' => ['update', ApiKey::query()->find($targets['apiKey'] ?? 0)],
            'api-keys.destroy' => ['delete', ApiKey::query()->find($targets['apiKey'] ?? 0)],
            default => [null, null],
        };

        if ($ability !== null) {
            abort_if($subject === null && $isExecution, 404);

            return $subject !== null && $this->groupBoundary->run(
                $actor,
                $subject instanceof UserGroup && $subject->is_instance,
                fn (): bool => $gate->allows($ability, $subject),
            );
        }

        return match ($purpose) {
            'passkey.destroy' => Passkey::query()->whereKey($targets['passkey'] ?? 0)->where('user_id', $actor->id)->exists(),
            'connected-apps.destroy' => $this->connected->activeGrantOf($actor, (string) ($targets['grantId'] ?? '')) !== null,
            'mcp-oauth.admin.grants.destroy' => $this->canRevokeGrant($actor, (string) ($targets['organisationId'] ?? ''), (string) ($targets['grantId'] ?? ''), $isExecution),
            default => true,
        };
    }

    private function canRevokeGrant(User $actor, string $organisation, string $grantId, bool $isExecution): bool
    {
        if (! $this->grants->canManageOrganisation($actor, $organisation)) {
            return false;
        }
        $grant = $this->grants->findInOrganisation($organisation, $grantId);
        abort_if($isExecution && ($grant === null || $grant->isRevoked), 404);

        return $grant !== null && ! $grant->isRevoked && ! $this->grants->isProtectedUser($grant->userIdentifier);
    }
}
