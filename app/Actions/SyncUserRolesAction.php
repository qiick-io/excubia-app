<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Role;
use App\Models\User;
use Qiick\Access\Contracts\ActorResolverContract;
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
    ) {}

    /**
     * @param  list<string>  $roles  role names
     */
    public function execute(User $user, array $roles, bool $isProvisioning = false): void
    {
        $roleIds = array_map(fn (string $name): int => (int) Role::findByName($name, 'web')->getKey(), $roles);
        $actor = $this->actors->current()->user;
        $this->resourceRoles->execute($user, $roleIds, $user->organisation_id,
            $isProvisioning || $actor === null || app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor));
        $synced = $user->roles()->orderBy('name')->get(['id', 'name']);

        activity()
            ->performedOn($user)
            ->event('roles_synced')
            ->withProperties(['role_names' => $synced->pluck('name')->values()->all()])
            ->log('User roles synced');
    }
}
