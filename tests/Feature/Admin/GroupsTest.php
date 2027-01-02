<?php

declare(strict_types=1);

use App\Actions\SaveUserGroupAction;
use App\Actions\SyncUserRolesAction;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\UserGroupController;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\ProjectPerimeterService;
use App\Services\SuperAdminGuardService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\EffectivePermissionResolver;

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
});

function groupMember(?RoleEnum $role = null, array $attributes = []): User
{
    $user = User::factory()->create($attributes);

    return $role === null ? $user : assignTestRole($user, $role->value);
}

function groupWithRoles(string $name, array $roles, array $users = []): UserGroup
{
    $group = new UserGroup(['name' => $name]);

    if (in_array(RoleEnum::SuperAdmin->value, $roles, true)) {
        $group->forceFill(['organisation_id' => null, 'is_instance' => true]);
    }

    $group->save();
    mutateTestGroupAssignment($group->roles(), 'sync', Role::query()->whereIn('name', $roles)->pluck('id'));
    mutateTestGroupAssignment($group->users(), 'sync', collect($users)->pluck('id'));

    return $group;
}

it('keeps group pages behind groups.manage', function () {
    $reader = groupMember(RoleEnum::Reader);
    $group = groupWithRoles('ops', []);

    $this->actingAs($reader)->get(route('groups.index'))->assertForbidden();
    $this->actingAs($reader)->post(route('groups.store'), ['name' => 'x'])->assertForbidden();
    $this->actingAs($reader)->put(route('groups.update', $group), ['name' => 'x'])->assertForbidden();
    $this->actingAs($reader)->delete(route('groups.destroy', $group))->assertForbidden();
});

it('lets a user gain and lose a permission through a group', function () {
    $admin = groupMember(RoleEnum::Admin);
    $member = groupMember();

    expect($member->can(PermissionEnum::CanShowProjects->value))->toBeFalse();

    $this->actingAs($admin)->post(route('groups.store'), [
        'name' => 'viewers',
        'roles' => [RoleEnum::Reader->value],
        'users' => [strtoupper($member->public_id)],
    ])->assertRedirect(route('groups.index'));

    $group = UserGroup::query()->where('name', 'viewers')->sole();

    expect($member->fresh()->can(PermissionEnum::CanShowProjects->value))->toBeTrue();

    $this->actingAs($member)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.permissions', [PermissionEnum::CanShowProjects->value]));

    $this->actingAs($admin)->put(route('groups.update', $group), [
        'name' => 'viewers',
        'roles' => [RoleEnum::Reader->value],
        'users' => [],
    ])->assertRedirect(route('groups.index'));

    expect($member->fresh()->can(PermissionEnum::CanShowProjects->value))->toBeFalse();
});

it('allows a trusted console write to remove an organisation group member without an actor', function () {
    groupMember(RoleEnum::SuperAdmin);
    $removed = groupMember();
    $remaining = groupMember();
    $group = groupWithRoles('viewers', [RoleEnum::Reader->value], [$removed, $remaining]);

    expect($removed->can(PermissionEnum::CanShowProjects->value))->toBeTrue();

    app(SaveUserGroupAction::class)->execute(
        null, $group, 'viewers', null, [RoleEnum::Reader->value], [$remaining->id],
    );

    expect($group->users()->pluck('users.id')->all())->toBe([$remaining->id])
        ->and($removed->can(PermissionEnum::CanShowProjects->value))->toBeFalse()
        ->and($remaining->can(PermissionEnum::CanShowProjects->value))->toBeTrue();
});

it('makes group members super-admins through a group role', function () {
    $member = groupMember();
    groupWithRoles('owners', [RoleEnum::SuperAdmin->value], [$member]);

    expect($member->can(PermissionEnum::CanManageProjectSettings->value))->toBeTrue();
});

it('lists and deletes groups', function () {
    $admin = groupMember(RoleEnum::Admin);
    $member = groupMember();
    $group = groupWithRoles('viewers', [RoleEnum::Reader->value], [$member]);

    $this->actingAs($admin)->get(route('groups.index'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/groups/index')
            ->has('groups.data', 1)
            ->where('groups.data.0.id', $group->public_id)
            ->where('groups.data.0.public_id', $group->public_id)
            ->where('groups.data.0.roles.0.id', Role::findByName(RoleEnum::Reader->value)->id)
            ->where('groups.data.0.users_count', 1)
            ->where('groups.data.0.users.0.id', $member->public_id));

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect(route('groups.index'));

    expect(UserGroup::query()->count())->toBe(0)
        ->and($member->fresh()->can(PermissionEnum::CanShowProjects->value))->toBeFalse();
});

it('never removes the last super-admin through a group', function () {
    $owner = groupMember();
    $group = groupWithRoles('owners', [RoleEnum::SuperAdmin->value], [$owner]);

    $this->actingAs($owner)->delete(route('groups.destroy', $group))->assertSessionHasErrors('group');
    $this->actingAs($owner)->put(route('groups.update', $group), ['name' => 'owners', 'roles' => [], 'users' => [$owner->id]])
        ->assertSessionHasErrors('roles');
    $this->actingAs($owner)->put(route('groups.update', $group), ['name' => 'owners', 'roles' => [RoleEnum::SuperAdmin->value], 'users' => []])
        ->assertSessionHasErrors('roles');

    expect($group->fresh()->users()->count())->toBe(1)
        ->and($owner->fresh()->can(PermissionEnum::CanManageProjectSettings->value))->toBeTrue();

    $successor = groupMember();
    app(ProjectPerimeterService::class)->asRecipient($owner, fn () => app(SyncUserRolesAction::class)
        ->execute($successor, [RoleEnum::SuperAdmin->value]));

    $this->actingAs($owner)->delete(route('groups.destroy', $group))->assertSessionHasNoErrors();

    expect(UserGroup::query()->count())->toBe(0);
});

it('protects a super-admin who is one only through a group', function () {
    $owner = groupMember();
    groupWithRoles('owners', [RoleEnum::SuperAdmin->value], [$owner]);

    $this->actingAs($owner)->delete(route('users.destroy', $owner))->assertForbidden();
    expect(app(SuperAdminGuardService::class)->isLastSuperAdmin($owner))->toBeTrue();
});

it('keeps super-admin groups away from admins', function () {
    $admin = groupMember(RoleEnum::Admin);
    $owners = groupWithRoles('owners', [RoleEnum::SuperAdmin->value], [groupMember()]);

    $this->actingAs($admin)->get(route('groups.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('groups.data', 0)
            ->where('roles', fn ($roles) => ! in_array(RoleEnum::SuperAdmin->value, collect($roles)->pluck('name')->all(), true)));
    $this->actingAs($admin)->put(route('groups.update', $owners), ['name' => 'owners', 'roles' => [], 'users' => [$admin->id]])->assertNotFound();
    $this->actingAs($admin)->delete(route('groups.destroy', $owners))->assertNotFound();
    $this->actingAs($admin)->post(route('groups.store'), [
        'name' => 'escalate',
        'roles' => [RoleEnum::SuperAdmin->value],
        'users' => [$admin->id],
    ])->assertSessionHasErrors('roles.0');

    expect($admin->fresh()->can(PermissionEnum::CanManageProjectSettings->value))->toBeFalse();
});

it('searches and sorts groups', function () {
    $admin = groupMember(RoleEnum::Admin);
    groupWithRoles('viewers', []);
    groupWithRoles('operators', []);
    UserGroup::query()->create(['name' => 'auditors', 'description' => 'Read-only operators']);

    $this->actingAs($admin)->get(route('groups.index', ['search' => 'operators', 'sort' => 'name', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('groups.data', 2)
            ->where('groups.data.0.name', 'operators')
            ->where('groups.data.1.name', 'auditors')
            ->where('filters', ['search' => 'operators', 'sort' => 'name', 'direction' => 'desc', 'trashed' => false]));
});

it('counts only usable group super-admins when guarding the last one', function () {
    $owner = groupMember(RoleEnum::SuperAdmin);
    $expired = groupMember();
    $group = groupWithRoles('owners', [RoleEnum::SuperAdmin->value], [$expired]);
    // The resolver ignores an expired membership: that user is no super-admin any more.
    mutateTestGroupAssignment($group->users(), 'updateExistingPivot', $expired->id, ['expires_at' => now()->subMinute()]);

    expect(app(SuperAdminGuardService::class)->isLastSuperAdmin($owner))->toBeTrue();

    expect(fn () => app(SuperAdminGuardService::class)->preventLosingLastSuperAdmin(
        fn () => removeTestRole($owner, RoleEnum::SuperAdmin->value),
    ))->toThrow(ValidationException::class);

    expect($owner->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});

it('removes the members beyond the first ID page of a save', function () {
    groupMember(RoleEnum::SuperAdmin);
    $remaining = groupMember();
    $group = groupWithRoles('viewers', [RoleEnum::Reader->value], [$remaining]);
    // 501 removals with ID pages of 500: the decisive one sits on the second page.
    $removedIds = User::factory()->count(501)->create()->modelKeys();
    mutateTestGroupAssignment($group->users(), 'syncWithoutDetaching', $removedIds);

    app(SaveUserGroupAction::class)->execute(null, $group, 'viewers', null, [RoleEnum::Reader->value], [$remaining->id]);

    // The last removed member sorts on the second page of the removal scan.
    expect($group->users()->pluck('users.id')->all())->toBe([$remaining->id]);
});

it('previews at most 100 members per listed group and keeps the rest when the drawer saves', function () {
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    $group = groupWithRoles('viewers', [RoleEnum::Reader->value]);
    $memberIds = User::factory()->count(UserGroupController::MEMBER_PREVIEW + 1)->create()->modelKeys();
    mutateTestGroupAssignment($group->users(), 'syncWithoutDetaching', $memberIds);

    $this->actingAs($superAdmin)->get(route('groups.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('groups.data.0.users', UserGroupController::MEMBER_PREVIEW)
            ->where('groups.data.0.users_count', UserGroupController::MEMBER_PREVIEW + 1)
            ->where('groups.data.0.is_user_list_complete', false)
            ->missing('projectGroups'));

    // A drawer that cannot list every member sends no `users`: every member stays.
    $this->actingAs($superAdmin)->put(route('groups.update', $group->public_id), [
        'name' => 'renamed', 'roles' => [RoleEnum::Reader->value],
    ])->assertSessionHasNoErrors();

    expect($group->fresh()->name)->toBe('renamed')
        ->and($group->users()->count())->toBe(UserGroupController::MEMBER_PREVIEW + 1);
});

it('lists project groups page by page as JSON for the drawer picker', function () {
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    ProjectGroup::query()->create(['name' => 'Client A']);
    ProjectGroup::query()->create(['name' => 'Client B']);

    $this->actingAs($superAdmin)->getJson(route('project-groups.index', ['search' => 'Client B']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Client B')->assertJsonPath('last_page', 1);
});

it('removes a user from unrequested groups beyond the first membership page and keeps unmanageable ones', function () {
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    $user = groupMember(RoleEnum::Reader);
    $now = now();
    $groups = array_map(fn (int $index): array => ['public_id' => (string) Str::uuid7(), 'name' => sprintf('Team %03d', $index), 'organisation_id' => $user->organisation_id, 'created_at' => $now, 'updated_at' => $now], range(1, 201));
    DB::table('user_groups')->insert($groups);
    $groupIds = UserGroup::query()->where('name', 'like', 'Team %')->orderBy('id')->pluck('id')->all();
    DB::table('user_group_user')->insert(array_map(fn (int $groupId): array => ['user_group_id' => $groupId, 'user_id' => $user->id, 'created_at' => $now, 'updated_at' => $now], $groupIds));
    $kept = UserGroup::query()->findOrFail($groupIds[0]);

    $this->actingAs($superAdmin)->put(route('users.update', $user), [
        'first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'timezone' => 'UTC',
        'roles' => [RoleEnum::Reader->value], 'is_active' => true, 'group_ids' => [$kept->public_id],
    ])->assertSessionHasNoErrors();

    // 200 removals with pages of 200: the last one sits on the second page.
    expect($user->groups()->pluck('user_groups.id')->all())->toBe([$kept->id]);
});

it('counts a super-admin through a group as another super-admin', function () {
    $owner = groupMember(RoleEnum::SuperAdmin);
    User::factory()->count(3)->create();
    $guard = app(SuperAdminGuardService::class);

    expect($guard->isLastSuperAdmin($owner))->toBeTrue();

    // Only role holders are read: the group holder is found without hydrating every active user.
    groupWithRoles('admins', [RoleEnum::SuperAdmin->value], [groupMember()]);
    app(EffectivePermissionResolver::class)->flush();

    expect($guard->isLastSuperAdmin($owner))->toBeFalse();
});

it('flags only the member who would mix super-admin with other roles', function () {
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    $member = groupMember();
    groupWithRoles('admins', [RoleEnum::SuperAdmin->value], [$member]);
    $clean = [groupMember()->id, groupMember()->id];

    // SQL narrows the check to super-admin holders; the error keeps the member's own index.
    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'readers', 'roles' => [RoleEnum::Reader->value], 'users' => [...$clean, $member->id],
    ])->assertSessionHasErrors('users.2')->assertSessionDoesntHaveErrors(['users.0', 'users.1']);
});

it('keeps super-admin alone through group roles too', function () {
    // #474: the exclusive super-admin rule applied only to a user's direct roles.
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    $reader = groupMember(RoleEnum::Reader);
    $member = groupMember(RoleEnum::SuperAdmin);

    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'mixed', 'roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value], 'users' => [],
    ])->assertSessionHasErrors('roles');

    // A member with direct roles cannot join a group that carries super-admin.
    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'admins', 'roles' => [RoleEnum::SuperAdmin->value], 'users' => [$reader->id],
    ])->assertSessionHasErrors('users.0');

    // A super-admin group's member cannot get other direct roles.
    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'admins', 'roles' => [RoleEnum::SuperAdmin->value], 'users' => [$member->id],
    ])->assertSessionHasNoErrors();
    $this->actingAs($superAdmin)->put(route('users.update', $member), [
        'first_name' => $member->first_name, 'last_name' => $member->last_name, 'email' => $member->email,
        'roles' => [RoleEnum::Reader->value], 'is_active' => true,
    ])->assertSessionHasErrors('roles');
});

it('lets a super-admin through a group be saved without direct roles and ignores expired memberships', function () {
    $superAdmin = groupMember(RoleEnum::SuperAdmin);
    $member = groupMember();
    $admins = groupWithRoles('admins', [RoleEnum::SuperAdmin->value], [$member]);

    $this->actingAs($superAdmin)->put(route('users.update', $member), [
        'first_name' => $member->first_name, 'last_name' => $member->last_name, 'email' => $member->email,
        'timezone' => 'UTC', 'roles' => [], 'is_active' => true,
    ])->assertSessionHasNoErrors();

    // Two groups together: super-admin from one, reader from another is refused.
    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'readers', 'roles' => [RoleEnum::Reader->value], 'users' => [$member->id],
    ])->assertSessionHasErrors('users.0');

    // An expired membership grants nothing, so it does not conflict.
    mutateTestGroupAssignment($admins->users(), 'updateExistingPivot', $member->id, ['expires_at' => now()->subDay()]);
    $this->actingAs($superAdmin)->post(route('groups.store'), [
        'name' => 'readers', 'roles' => [RoleEnum::Reader->value], 'users' => [$member->id],
    ])->assertSessionHasNoErrors();
});

it('lists soft-deleted groups in the trash and restores them', function () {
    $admin = groupMember(RoleEnum::Admin);
    $group = groupWithRoles('ops', [RoleEnum::Reader->value]);

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect(route('groups.index'));

    expect(UserGroup::query()->whereKey($group->id)->exists())->toBeFalse()
        ->and(UserGroup::withTrashed()->whereKey($group->id)->exists())->toBeTrue();

    $this->actingAs($admin)->get(route('groups.index', ['trashed' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/groups/index')
            ->where('filters.trashed', true)
            ->has('groups.data', 1)
            ->where('groups.data.0.public_id', $group->public_id)
            ->where('groups.data.0.can_restore', true));

    $this->actingAs($admin)->post(route('groups.restore', $group->public_id))
        ->assertRedirect(route('groups.index', ['trashed' => 1]));

    expect(UserGroup::query()->whereKey($group->id)->exists())->toBeTrue();
});

it('permanently deletes a trashed group when the typed name matches', function () {
    $admin = groupMember(RoleEnum::Admin);
    $group = groupWithRoles('temp', [RoleEnum::Reader->value]);
    $publicId = $group->public_id;
    $name = $group->name;

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect();
    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $publicId), ['confirmation' => $name])
        ->assertRedirect(route('groups.index', ['trashed' => 1]));

    expect(UserGroup::withTrashed()->where('public_id', $publicId)->exists())->toBeFalse();
});

it('rejects force-delete when the typed name is missing, wrong, whitespace-padded or stale', function () {
    $admin = groupMember(RoleEnum::Admin);
    $group = groupWithRoles('keep-me', [RoleEnum::Reader->value]);
    $publicId = $group->public_id;

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect();

    $this->actingAs($admin)->delete(route('groups.force-destroy', $publicId))
        ->assertSessionHasErrors('confirmation');
    expect(UserGroup::onlyTrashed()->where('public_id', $publicId)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $publicId), ['confirmation' => 'wrong-name'])
        ->assertSessionHasErrors('confirmation');
    expect(UserGroup::onlyTrashed()->where('public_id', $publicId)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $publicId), ['confirmation' => ' keep-me '])
        ->assertSessionHasErrors('confirmation');
    expect(UserGroup::onlyTrashed()->where('public_id', $publicId)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $publicId), ['confirmation' => ['keep-me']])
        ->assertSessionHasErrors('confirmation');
    expect(UserGroup::onlyTrashed()->where('public_id', $publicId)->exists())->toBeTrue();

    UserGroup::onlyTrashed()->where('public_id', $publicId)->update(['name' => 'renamed']);

    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $publicId), ['confirmation' => 'keep-me'])
        ->assertSessionHasErrors('confirmation');
    expect(UserGroup::onlyTrashed()->where('public_id', $publicId)->exists())->toBeTrue();
});

it('shows the empty trash state and 404s for a missing trashed group', function () {
    $admin = groupMember(RoleEnum::Admin);

    $this->actingAs($admin)->get(route('groups.index', ['trashed' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/groups/index')
            ->where('filters.trashed', true)
            ->has('groups.data', 0));

    $this->actingAs($admin)->post(route('groups.restore', (string) Str::uuid()))
        ->assertNotFound();
    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', (string) Str::uuid()), ['confirmation' => 'missing'])
        ->assertNotFound();
});

it('404s live group writes addressed by their internal database key', function () {
    $admin = groupMember(RoleEnum::Admin);
    $group = groupWithRoles('numeric-live', [RoleEnum::Reader->value]);

    $this->actingAs($admin)->putJson(route('groups.update', $group->id), ['name' => 'renamed'])->assertNotFound();
    $this->deleteJson(route('groups.destroy', $group->id))->assertNotFound();

    expect($group->fresh()->name)->toBe('numeric-live')
        ->and($group->fresh()->trashed())->toBeFalse();
});

it('404s trash actions that use a numeric database id instead of public_id', function (string $method, string $routeName, array $payload = []) {
    $admin = groupMember(RoleEnum::Admin);
    $group = groupWithRoles('numeric-trash', [RoleEnum::Reader->value]);

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect();

    $this->actingAs($admin)->call($method, route($routeName, (string) $group->id), $payload)->assertNotFound();

    expect(UserGroup::onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
})->with([
    'restore' => ['POST', 'groups.restore', []],
    'force delete' => ['DELETE', 'groups.force-destroy', ['confirmation' => 'numeric-trash']],
]);
