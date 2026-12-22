<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PermissionEnum;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Groups\UserGroup;
use Qiick\Audit\Audit;

/**
 * Maps the package's guarded lifecycle to Excubia's management policies.
 * The package proves containment and holds the shared write lock.
 */
class ResourceAccessGovernanceService implements ResourceGrantGovernanceContract, ResourceRoleDelegationContract
{
    private ?User $credentialOwner = null;

    private ?Project $pushProject = null;

    private bool $isSyncingSetupPermissions = false;

    public function __construct(
        private readonly ActorResolverContract $actors,
        private readonly EffectivePermissionResolverService $permissions,
        private readonly RoleGrantService $roleGrants,
    ) {}

    public function authorize(?string $organisationId, string $operation): int|string|null
    {
        $context = $this->actors->current();
        $actor = $context->user;

        if ($context->isApiActor() || ($organisationId !== null && ! Organisation::query()->useWritePdo()->whereKey($organisationId)->exists())) {
            throw new AuthorizationException;
        }

        if ($operation === 'provision-create' && $this->credentialOwner?->organisation_id === $organisationId
            && $actor instanceof User && $actor->is($this->credentialOwner)) {
            return $actor->id;
        }

        if ($operation === 'provision-create' && $this->pushProject?->organisation_id === $organisationId
            && $actor instanceof User && $actor->organisation_id === $organisationId
            && ($this->permissions->hasPermission($actor, PermissionEnum::CanCreateProjects->value)
                || $this->permissions->hasPermission($actor, PermissionEnum::CanEditProjects->value))) {
            return $actor->id;
        }

        if ($this->isSyncingSetupPermissions && $actor === null && $operation === 'provision-create'
            && $organisationId === Organisation::DEFAULT_ID) {
            return null;
        }

        // Only fixed bootstrap and provisioning operations are available to unattended callers.
        if ($actor === null && in_array($operation, ['provision-principal-activation', 'provision-role-sync'], true)
            && in_array(request()->route()?->getName(), ['setup.admin.store', 'oidc.callback'], true)) {
            return null;
        }

        if ($actor === null && app()->runningInConsole() && in_array($operation, [
            'provision-create', 'provision-principal-activation', 'provision-role-sync',
            'provision-group-membership', 'provision-group-role-sync', 'provision-group-member-removal',
            'provision-group-delete', 'revoke',
            'bypass-maintenance', 'bypass-migration', 'bypass-erasure', 'prune',
        ], true)) {
            return null;
        }

        $isInstanceAdministration = $actor instanceof User && $this->permissions->isActorSuperAdmin($actor)
            && (($organisationId === null && str_contains($operation, 'group-'))
                || in_array($operation, ['provision-role-sync', 'provision-principal-activation'], true));

        if (! $actor instanceof User || ! $actor->is_active || ($actor->organisation_id !== $organisationId && ! $isInstanceAdministration)) {
            throw new AuthorizationException;
        }

        $permission = match ($operation) {
            'provision-principal-activation' => null,
            'role-sync', 'provision-role-sync', 'principal-activation' => PermissionEnum::CanEditUsers,
            'group-membership', 'group-member-removal', 'group-role-sync', 'group-restore',
            'provision-group-membership', 'provision-group-role-sync', 'provision-group-restore' => PermissionEnum::CanEditGroups,
            'group-delete', 'group-force-delete' => PermissionEnum::CanDeleteGroups,
            default => null,
        };

        if ($operation === 'provision-principal-activation'
            || ($permission !== null && $this->permissions->hasPermission($actor, $permission->value))
            || (in_array($operation, ['create', 'revoke', 'provision-create'], true) && $this->permissions->isAdmin($actor))
            || ($operation === 'revoke' && ($this->permissions->hasPermission($actor, PermissionEnum::CanDeleteProjects->value)
                || $this->permissions->hasPermission($actor, PermissionEnum::CanDeleteProjectGroups->value)))) {
            return $actor->id;
        }

        throw new AuthorizationException;
    }

    /**
     * Allows the built-in admin grant during permission sync, after the first-admin action
     * has checked the one-time token and empty users table under the setup lock.
     *
     * @param  Closure(): void  $syncPermissions
     */
    public function withSetupPermissionSync(Closure $syncPermissions): void
    {
        $wasSyncingSetupPermissions = $this->isSyncingSetupPermissions;
        $this->isSyncingSetupPermissions = true;

        try {
            $syncPermissions();
        } finally {
            $this->isSyncingSetupPermissions = $wasSyncingSetupPermissions;
        }
    }

    /** @param Closure(): mixed $issue */
    public function withOwnerApprovedCredential(User $owner, Closure $issue): void
    {
        $previousOwner = $this->credentialOwner;
        $this->credentialOwner = $owner;

        try {
            $issue();
        } finally {
            $this->credentialOwner = $previousOwner;
        }
    }

    /** @param Closure(): void $issue */
    public function withProjectPushApproval(Project $project, Closure $issue): void
    {
        $previousProject = $this->pushProject;
        $this->pushProject = $project;

        try {
            $issue();
        } finally {
            $this->pushProject = $previousProject;
        }
    }

    public function assertDelegable(ResourceGrantData $grant): void
    {
        if ($grant->resourceType !== ProjectPerimeterService::PROJECT || $grant->scope->kind !== 'project-group') {
            throw new AuthorizationException;
        }
    }

    public function record(Connection $database, string $operation, ?array $before, ?array $after): void
    {
        // The audit stores stable references and avoids names, member identifiers and operands.
        $organisationId = $after['organisation_id'] ?? $before['organisation_id'] ?? null;
        $activity = activity('access')->event($operation)->withProperties(array_filter([
            'organisation_id' => $organisationId,
            'public_id' => $after['public_id'] ?? $before['public_id'] ?? null,
            'reason' => $after['reason'] ?? null,
        ]));

        if (is_string($organisationId)) {
            $activity->tap(Audit::inOrganisation($organisationId));
        }

        $activity->log('Resource access changed');
    }

    public function assertRoleChange(Model&Authenticatable $subject, array $roleIds, ?string $organisationId): void
    {
        if (! $subject instanceof User || $subject->organisation_id !== $organisationId) {
            throw new AuthorizationException;
        }

        $this->assertAssignableRoles($roleIds);
    }

    public function assertGroupChange(UserGroup $group, string $operation, ?Authenticatable $member, array $roleIds, ?DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt): void
    {
        if ($member !== null && (! $member instanceof User || (! $group->is_instance && $member->organisation_id !== $group->organisation_id))) {
            throw new AuthorizationException;
        }

        // Restore re-admits the group's existing roles; load them when the write path passes none.
        if (in_array($operation, ['group-membership', 'group-restore'], true)) {
            $roleIds = array_values($group->roles()->pluck('roles.id')->map(intval(...))->all());
        }

        $this->assertAssignableRoles($roleIds);
    }

    public function assertPrincipalActivation(Authenticatable $user, ?string $organisationId, ?string $principalPublicId): void
    {
        if (! $user instanceof User || $organisationId === null
            || ($principalPublicId === null ? getPermissionsTeamId() !== $organisationId : $user->organisation_id !== $organisationId)) {
            throw new AuthorizationException;
        }
    }

    /** @param list<int> $roleIds */
    private function assertAssignableRoles(array $roleIds): void
    {
        $actor = $this->actors->current()->user;

        $roleNames = array_values(Role::query()->whereKey($roleIds)->pluck('name')->map(strval(...))->all());

        if ($actor instanceof User && ! $this->roleGrants->canGrantRoles($actor, $roleNames)) {
            throw new AuthorizationException;
        }
    }
}
