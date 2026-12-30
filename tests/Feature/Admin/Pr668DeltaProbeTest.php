<?php

declare(strict_types=1);

// Delta probes for PR #668 (G1 drawer assignable-slice). Reuses probeGroup / probeDrawerPayload
// from Pr668ProbeTest.php.

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once dirname(__DIR__, 2).'/Support/Pr668ProbeHelpers.php';

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

it('D1: rejects a direct update that adds an unmanageable group the user is not in', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $instance = probeGroup('instance-supers', [RoleEnum::SuperAdmin->value], isInstance: true);

    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => [$instance->public_id]]))
        ->assertSessionHasErrors('group_ids.0');

    expect($instance->users()->whereKey($target->id)->exists())->toBeFalse();
});

it('D2: adds an assignable group while keeping a listed unmanageable membership', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $instance = probeGroup('instance-crew', [], [$target], isInstance: true);
    $crew = probeGroup('crew', [RoleEnum::Reader->value]);

    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => [$instance->public_id, strtoupper($crew->public_id)]]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($instance->users()->whereKey($target->id)->exists())->toBeTrue()
        ->and($crew->users()->whereKey($target->id)->exists())->toBeTrue()
        ->and($target->fresh()->timezone)->toBe('Europe/Rome');
});

it('D3: keeps memberships with no error when a holder of no group permission sends empty group_ids', function () {
    Role::create(['name' => 'user-manager'])->givePermissionTo([
        PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanShowProjects->value,
    ]);
    $manager = assignTestRole(User::factory()->create(), 'user-manager');
    Role::create(['name' => 'viewer-lite'])->givePermissionTo([PermissionEnum::CanShowProjects->value]);
    $target = assignTestRole(User::factory()->create(), 'viewer-lite');
    $group = probeGroup('crew', [], [$target]);

    $this->actingAs($manager)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => []]))
        ->assertSessionHasNoErrors();

    expect($group->users()->whereKey($target->id)->exists())->toBeTrue();
});

it('D4: lets an admin save themselves while listing an unmanageable membership, but not join a group', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $instance = probeGroup('instance-crew', [], [$admin], isInstance: true);
    $crew = probeGroup('crew', [RoleEnum::Reader->value]);

    $this->actingAs($admin)
        ->put(route('users.update', $admin), probeDrawerPayload($admin))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->put(route('users.update', $admin), probeDrawerPayload($admin, ['group_ids' => [$instance->public_id, $crew->public_id]]))
        ->assertSessionHasErrors('group_ids');

    expect($crew->users()->whereKey($admin->id)->exists())->toBeFalse()
        ->and($instance->users()->whereKey($admin->id)->exists())->toBeTrue();
});

it('D5: keeps every membership when group_ids is omitted (drawer unchanged or hidden)', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $crew = probeGroup('crew', [RoleEnum::Reader->value], [$target]);
    $payload = probeDrawerPayload($target);
    unset($payload['group_ids']);

    $this->actingAs($admin)->put(route('users.update', $target), $payload)->assertSessionHasNoErrors();

    expect($crew->users()->whereKey($target->id)->exists())->toBeTrue()
        ->and($target->fresh()->timezone)->toBe('Europe/Rome');
});

it('D6: accepts the real drawer payload (assignable slice only) for a user in an unmanageable group', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $instance = probeGroup('instance-crew', [], [$target], isInstance: true);
    $crew = probeGroup('crew', [RoleEnum::Reader->value]);

    // user-form-drawer.tsx submits only the assignable ids when that slice changed.
    $this->actingAs($admin)
        ->put(route('users.update', $target), probeDrawerPayload($target, ['group_ids' => [$crew->public_id]]))
        ->assertSessionHasNoErrors();

    expect($crew->users()->whereKey($target->id)->exists())->toBeTrue()
        ->and($instance->users()->whereKey($target->id)->exists())->toBeTrue();
});
