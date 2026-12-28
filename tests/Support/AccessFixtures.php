<?php

declare(strict_types=1);

use App\Actions\SyncUserGroupProjectGrantsAction;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\ProjectPerimeterService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Date;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\SyncResourceRolesAction;
use Spatie\Permission\Models\Role;

/** Provision a fixture in its own team, independently of the current HTTP test actor. */
function provisionTestAccess(?string $organisationId, Closure $provision): void
{
    $teams = app(TeamContextContract::class);
    $previousTeam = $teams->currentId();
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::Unattended, null));

    try {
        $teams->switchTo($organisationId);
        $provision();
    } finally {
        $teams->switchTo($previousTeam);
        $context->pop();
    }
}

/** Resolve the requested roles under the subject's team before syncing the direct assignment. */
function mutateTestRole(User $user, string $method, string|Role|array ...$roles): User
{
    provisionTestAccess($user->organisation_id, function () use ($user, $method, $roles): void {
        $roleIds = collect($roles)->flatten()->map(fn (string|Role $role): int => (int) ($role instanceof Role ? $role : Role::findByName($role, 'web'))->getKey())->all();
        $currentIds = $user->roles()->allRelatedIds()->map(intval(...))->all();
        $syncedIds = match ($method) {
            'assign' => array_unique([...$currentIds, ...$roleIds]),
            'sync' => $roleIds,
            'remove' => array_diff($currentIds, $roleIds),
        };

        app(SyncResourceRolesAction::class)->execute($user, array_values($syncedIds), $user->organisation_id, isProvisioning: true);
    });

    return $user;
}

function assignTestRole(User $user, string|Role|array ...$roles): User
{
    return mutateTestRole($user, 'assign', ...$roles);
}

function syncTestRoles(User $user, string|array ...$roles): User
{
    return mutateTestRole($user, 'sync', ...$roles);
}

function removeTestRole(User $user, string ...$roles): User
{
    return mutateTestRole($user, 'remove', ...$roles);
}

/** Seed an invalid legacy assignment so the application's write guards can detect it. */
function insertMixedSuperAdminTestRoles(User $user, string $otherRole): User
{
    assignTestRole($user, RoleEnum::SuperAdmin->value);
    provisionTestAccess($user->organisation_id, function () use ($user, $otherRole): void {
        $roles = $user->roles();
        $roles->newPivotStatement()->insert([
            $roles->getRelatedPivotKeyName() => Role::findByName($otherRole, 'web')->getKey(),
            $roles->getForeignPivotKeyName() => $user->getKey(),
            $roles->getMorphType() => $user->getMorphClass(),
            config()->string('permission.column_names.team_foreign_key') => $user->organisation_id,
        ]);
        app(EffectivePermissionResolver::class)->forget($user);
    });

    return $user;
}

/** @param BelongsToMany<*, *> $relation */
function mutateTestGroupAssignment(BelongsToMany $relation, string $method, mixed ...$arguments): void
{
    $group = $relation->getParent();

    if ($group->is_instance) {
        // Tests bootstrap the first instance group before any super-admin can manage it.
        $group->belongsToMany($relation->getRelated()::class, $relation->getTable(), $relation->getForeignPivotKeyName(), $relation->getRelatedPivotKeyName())
            ->withTimestamps()->{$method}(...$arguments);
        app(EffectivePermissionResolver::class)->flush();

        return;
    }

    provisionTestAccess($group->organisation_id, function () use ($group, $relation, $method, $arguments): void {
        $write = app(WriteResourceGroupAction::class);

        if ($relation->getRelated() instanceof Role) {
            $write->syncRoles($group, collect($arguments[0])->map(intval(...))->values()->all(), isProvisioning: true);

            return;
        }

        $members = in_array($method, ['attach', 'updateExistingPivot'], true)
            ? collect([$arguments[0] => $arguments[1] ?? []])
            : collect($arguments[0] ?? [])->mapWithKeys(static fn (mixed $value, int $key): array => is_array($value) ? [$key => $value] : [$value => []]);

        if (in_array($method, ['sync', 'detach'], true)) {
            foreach ($group->users()->whereKeyNot($members->keys()->all())->get() as $member) {
                $write->removeMember($group, $member, isProvisioning: true);
            }
        }

        foreach ($members as $id => $attributes) {
            $write->addMember($group, User::query()->findOrFail($id),
                isset($attributes['starts_at']) ? Date::parse($attributes['starts_at'])->toDateTimeImmutable() : null,
                isset($attributes['expires_at']) ? Date::parse($attributes['expires_at'])->toDateTimeImmutable() : null,
                isProvisioning: true);
        }
    });
}

function deleteTestGroup(UserGroup $group): void
{
    provisionTestAccess($group->organisation_id, fn () => app(WriteResourceGroupAction::class)->delete($group, isProvisioning: true));
    $group->refresh();
}

function restoreTestGroup(UserGroup $group, User $administrator): void
{
    app(ProjectPerimeterService::class)->asRecipient($administrator, fn () => app(WriteResourceGroupAction::class)->restore($group));
    $group->refresh();
}

/** @param list<int> $projectGroupIds */
function syncTestGroupProjectGrants(UserGroup $group, array $projectGroupIds): void
{
    $context = app(AccessContext::class);
    $context->push(new ActorContextData(ActorKindEnum::Unattended, null));

    try {
        app(SyncUserGroupProjectGrantsAction::class)->execute($group, $projectGroupIds, isProvisioning: true);
    } finally {
        $context->pop();
    }
}
