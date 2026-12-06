<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;

/**
 * Shared fixtures for the PR #668 group_ids drawer probes (parallel-safe).
 */
function probeGroup(string $name, array $roles, array $users = [], bool $isInstance = false): UserGroup
{
    $group = new UserGroup(['name' => $name]);

    if ($isInstance) {
        $group->forceFill(['organisation_id' => null, 'is_instance' => true]);
    }

    $group->save();
    mutateTestGroupAssignment($group->roles(), 'sync', Role::query()->whereIn('name', $roles)->pluck('id'));
    mutateTestGroupAssignment($group->users(), 'sync', collect($users)->pluck('id'));

    return $group;
}

/** The payload the Users drawer now submits: role_ids + group_ids pre-filled from the row. */
function probeDrawerPayload(User $target, array $overrides = []): array
{
    $target->load('roles', 'groups');

    return [
        'first_name' => $target->first_name,
        'last_name' => $target->last_name,
        'email' => $target->email,
        'username' => $target->username,
        'timezone' => 'Europe/Rome',
        'password' => '',
        'is_active' => true,
        'role_ids' => $target->roles->pluck('id')->map(intval(...))->all(),
        'group_ids' => $target->groups->pluck('id')->map(intval(...))->all(),
        ...$overrides,
    ];
}
