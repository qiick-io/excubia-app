<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Models\UserGroup;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instance-admin groups use the installation boundary. Only a verified
 * super-admin can enter that boundary for a group write.
 */
class BindUserGroupWriteTeamMiddleware
{
    public function __construct(
        private readonly TeamContextContract $teams,
        private readonly EffectivePermissionResolver $permissions,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $group = $this->resolveGroup($request);
        $isInstanceWrite = $group instanceof UserGroup ? $group->is_instance
            : in_array(RoleEnum::SuperAdmin->value, $request->array('roles'), true);

        if (! $isInstanceWrite || ! $actor instanceof User || ! $this->permissions->isActorSuperAdmin($actor)) {
            return $next($request);
        }

        $previousTeam = $this->teams->currentId();
        $this->teams->switchTo(null);

        try {
            return $next($request);
        } finally {
            $this->teams->switchTo($previousTeam);
        }
    }

    /**
     * Live group writes already bind a UserGroup. Trash routes pass a public_id string;
     * resolve the trashed row so instance groups switch to the installation team.
     */
    private function resolveGroup(Request $request): ?UserGroup
    {
        $group = $request->route('group');

        if ($group instanceof UserGroup) {
            return $group;
        }

        if (! is_string($group) || $group === '') {
            return null;
        }

        $actor = $request->user();

        return UserGroup::resolveTrashedForActor(
            $group,
            $actor instanceof User ? $actor : null,
        );
    }
}
