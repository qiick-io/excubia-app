<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RoleEnum;
use App\Exceptions\InstanceSuperAdminAlreadyBootstrappedException;
use App\Models\Role;
use App\Models\User;
use App\Services\ResourceAccessGovernanceService;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Groups\BootstrapInstanceSuperAdminAction;
use Qiick\Access\Resources\SyncResourceRolesAction;
use Spatie\Permission\Models\Role as SpatieRole;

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
        private readonly BootstrapInstanceSuperAdminAction $bootstrap,
        private readonly ResourceAccessGovernanceService $governance,
    ) {}

    /** Grants initial instance authority inside the guarded user-creation transaction. */
    public function bootstrapInstanceSuperAdmin(User $user): void
    {
        $this->governance->authorize($user->organisation_id, 'provision-role-sync');

        try {
            $this->bootstrap->execute($user);
        } catch (LogicException $exception) {
            // shortcut: The package reports these refusals through messages until it exposes a typed exception.
            if (! in_array($exception->getMessage(), [
                'The first instance super-admin has already been bootstrapped.',
                'An instance super-admin assignment already exists.',
            ], true)) {
                throw $exception;
            }

            throw new InstanceSuperAdminAlreadyBootstrappedException(previous: $exception);
        }

        // Keep the existing audit entries when the package grants the role through a group.
        $this->governance->record($user->getConnection(), 'role-sync', null, ['organisation_id' => $user->organisation_id]);
        $this->recordRolesSynced($user, [RoleEnum::SuperAdmin->value]);
    }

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

        $roleNames = $synced->map(static fn (Model $role): string => $role instanceof SpatieRole
            ? $role->name
            : throw new LogicException('Role audit requires a Spatie role model.'))->all();
        $this->recordRolesSynced($user, array_values($roleNames));
    }

    /** @param list<string> $roles */
    private function recordRolesSynced(User $user, array $roles): void
    {
        activity()
            ->performedOn($user)
            ->event('roles_synced')
            ->withProperties(['role_names' => $roles])
            ->log('User roles synced');
    }
}
