<?php

declare(strict_types=1);

// Regression probes for PR #668 group_ids drawer fixes (F1/F2) and related guards.

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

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

it('F1: lets a can-edit-users holder without group permissions save a grouped user from the drawer', function () {
    Role::create(['name' => 'user-manager'])->givePermissionTo([
        PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanShowProjects->value,
    ]);
    $manager = assignTestRole(User::factory()->create(), 'user-manager');
    Role::create(['name' => 'viewer-lite'])->givePermissionTo([PermissionEnum::CanShowProjects->value]);
    $target = assignTestRole(User::factory()->create(), 'viewer-lite');
    probeGroup('crew', [], [$target]);

    $this->actingAs($manager)
        ->put(route('users.update', $target), probeDrawerPayload($target))
        ->assertSessionHasNoErrors();

    expect($target->fresh()->timezone)->toBe('Europe/Rome');
});

it('F1b: lets an admin save a user who is in a group the admin cannot manage (instance group)', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    probeGroup('instance-crew', [], [$target], isInstance: true);

    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target))
        ->assertSessionHasNoErrors();

    expect($target->fresh()->timezone)->toBe('Europe/Rome');
});

it('F2: keeps an unmanageable membership when group_ids omits it (drawer assignable slice)', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = probeGroup('instance-crew', [], [$target], isInstance: true);

    expect($admin->can('update', $group))->toBeFalse();

    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => []]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($group->users()->whereKey($target->id)->exists())->toBeTrue();
});

it('F3: keeps the legacy roles name list working on update without role_ids or group_ids', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = probeGroup('crew', [], [$target]);

    $this->actingAs($admin)
        ->put(route('users.update', $target), [
            'first_name' => 'X', 'email' => $target->email, 'timezone' => 'Asia/Tokyo',
            'password' => '', 'is_active' => true, 'roles' => [RoleEnum::Admin->value],
        ])
        ->assertSessionHasNoErrors();

    expect($target->fresh()->hasRole(RoleEnum::Admin->value))->toBeTrue()
        ->and($target->fresh()->timezone)->toBe('Asia/Tokyo')
        ->and($group->users()->whereKey($target->id)->exists())->toBeTrue();
});

it('F4: stops a non-super-admin from joining a group through their own drawer', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $group = probeGroup('crew', [RoleEnum::Reader->value]);

    $this->actingAs($admin)
        ->put(route('users.update', $admin), probeDrawerPayload($admin, ['group_ids' => [$group->id]]))
        ->assertSessionHasErrors('group_ids');

    expect($group->users()->whereKey($admin->id)->exists())->toBeFalse();
});

it('F5: rejects role_ids the actor cannot grant even when roles names look harmless', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $superId = (int) Role::query()->where('name', RoleEnum::SuperAdmin->value)->value('id');

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'first_name' => 'E', 'email' => 'esc@example.com', 'timezone' => 'UTC',
            'password' => 'correct-horse-battery', 'is_active' => true,
            'roles' => [RoleEnum::Reader->value], 'role_ids' => [$superId],
        ])
        ->assertSessionHasErrors();

    expect(User::query()->where('email', 'esc@example.com')->exists())->toBeFalse();
});

it('F6: rejects a group the actor cannot update on create (instance super-admin group)', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $group = probeGroup('supers', [RoleEnum::SuperAdmin->value], isInstance: true);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'first_name' => 'E', 'email' => 'esc2@example.com', 'timezone' => 'UTC',
            'password' => 'correct-horse-battery', 'is_active' => true,
            'roles' => [RoleEnum::Reader->value], 'group_ids' => [$group->id],
        ])
        ->assertSessionHasErrors('group_ids.0');

    expect($group->users()->count())->toBe(0);
});

it('F2b: still saves other fields when group_ids omits an unmanageable membership', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(['timezone' => 'UTC']), RoleEnum::Reader->value);
    $group = probeGroup('instance-crew', [], [$target], isInstance: true);

    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => []]))
        ->assertSessionHasNoErrors();

    expect($target->fresh()->timezone)->toBe('Europe/Rome')
        ->and($group->users()->whereKey($target->id)->exists())->toBeTrue();
});

it('F2c: does not let a holder of no group permission strip a group membership through group_ids', function () {
    Role::create(['name' => 'user-manager'])->givePermissionTo([
        PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanShowProjects->value,
    ]);
    $manager = assignTestRole(User::factory()->create(), 'user-manager');
    Role::create(['name' => 'viewer-lite'])->givePermissionTo([PermissionEnum::CanShowProjects->value]);
    $target = assignTestRole(User::factory()->create(), 'viewer-lite');
    $group = probeGroup('crew', [], [$target]);

    $this->actingAs($manager)->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => []]));

    expect($group->users()->whereKey($target->id)->exists())->toBeTrue();
});

it('F2d: does not let an admin strip a membership of a group whose roles they cannot grant', function () {
    Role::create(['name' => 'user-manager'])->givePermissionTo([
        PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanShowGroups->value, PermissionEnum::CanEditGroups->value,
        PermissionEnum::CanShowProjects->value,
    ]);
    $manager = assignTestRole(User::factory()->create(), 'user-manager');
    // A group carrying the manager's own role is grantable; one carrying admin is not.
    $target = assignTestRole(User::factory()->create(), 'user-manager');
    $group = probeGroup('admins', [RoleEnum::Admin->value]);
    $canTouchBefore = $manager->can('update', $target);
    mutateTestGroupAssignment($group->users(), 'sync', [$target->id]);

    expect($manager->can('update', $group))->toBeFalse();

    $this->actingAs($manager)->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => []]));

    expect($group->users()->whereKey($target->id)->exists())->toBeTrue()
        ->and($canTouchBefore)->toBeTrue();
});
