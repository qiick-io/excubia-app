<?php

declare(strict_types=1);

use App\Actions\SyncUserGroupProjectGrantsAction;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\ResourceRoleWriteContextService;

/**
 * Legacy feature fixtures may construct corrupt data deliberately. Keep those
 * writes explicit and inside the package's model/pivot capability.
 */
function mutateTestRole(User $user, string $method, mixed ...$roles): User
{
    $user->getConnection()->transaction(fn () => app(ResourceRoleWriteContextService::class)
        ->run($user, fn () => $user->{$method}(...$roles)));

    return $user;
}

function assignTestRole(User $user, mixed ...$roles): User
{
    return mutateTestRole($user, 'assignRole', ...$roles);
}

function syncTestRoles(User $user, mixed ...$roles): User
{
    return mutateTestRole($user, 'syncRoles', ...$roles);
}

function removeTestRole(User $user, mixed ...$roles): User
{
    return mutateTestRole($user, 'removeRole', ...$roles);
}

/** @param BelongsToMany<*, *> $relation */
function mutateTestGroupAssignment(BelongsToMany $relation, string $method, mixed ...$arguments): void
{
    $group = $relation->getParent();
    mutateTestGroup($group, fn () => $relation->{$method}(...$arguments));
}

function mutateTestGroupLifecycle(UserGroup $group, string $method): void
{
    mutateTestGroup($group, fn () => $group->{$method}());
}

/** @param Closure(): mixed $mutation */
function mutateTestGroup(UserGroup $group, Closure $mutation): void
{
    $group->getConnection()->transaction(fn () => app(ResourceRoleWriteContextService::class)->run($group, $mutation));
    app(EffectivePermissionResolver::class)->flush();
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
