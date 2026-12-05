<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Role;
use App\Models\User;
use App\Services\SidebarProjectsService;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Resources\SyncResourceRolesAction;

/**
 * Replaces the direct roles of a user and logs a `roles_synced` activity (role changes are not
 * model attributes, so the model log misses them).
 */
class SyncUserRolesAction
{
    public function __construct(
        private readonly SyncResourceRolesAction $resourceRoles,
        private readonly ActorResolverContract $actors,
        private readonly TeamContextContract $teams,
    ) {}

    /**
     * @param  list<string>  $roles  role names
     */
    public function execute(User $user, array $roles, bool $isProvisioning = false): void
    {
        $organisationId = $user->organisation_id;
        $previousTeam = $this->teams->currentId();
        $actor = $this->actors->current()->user;
        $canProvision = $isProvisioning || $actor === null || app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor);

        // An instance administrator can edit a member in another team. Resolve names in the
        // target's team so identical role names cannot select the caller's role definitions.
        if ($canProvision && $previousTeam !== $organisationId) {
            $this->teams->switchTo($organisationId);
        }

        try {
            $roleIds = array_map(fn (string $name): int => (int) Role::findByName($name, 'web')->getKey(), $roles);
            $this->resourceRoles->execute($user, $roleIds, $organisationId, $canProvision);
            $synced = $user->roles()->orderBy('name')->get(['id', 'name']);
        } finally {
            if ($this->teams->currentId() !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }
        }

        activity()
            ->performedOn($user)
            ->event('roles_synced')
            ->withProperties(['role_names' => $synced->pluck('name')->values()->all()])
            ->log('User roles synced');

        // Roles change project visibility in the sidebar (#663).
        SidebarProjectsService::forget($user);
    }
}
