<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Actions\DeleteRoleAction;
use App\Actions\DeleteUserAction;
use App\Actions\DeleteUserGroupAction;
use App\Actions\SaveUserGroupAction;
use App\Actions\UpdateUserAction;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use App\Services\OidcBreakGlassPolicyService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Qiick\Access\ExclusiveSuperAdminException;

/*
 * Every role and group write goes through qiick/laravel-access ExclusiveSuperAdmin::write()
 * (0.1.0-beta.3): super-admin stands alone, and an actor who may not manage super-admins never
 * makes one. A refused write rolls back whole.
 */

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
});

it('refuses an admin who creates a super-admin and leaves no user behind', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

    expect(fn () => app(CreateUserAction::class)->execute($admin, 'New', null, 'new@example.test', null, 'secret-password-123', [RoleEnum::SuperAdmin->value]))
        ->toThrow(ExclusiveSuperAdminException::class);

    expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
});

it('refuses bootstrap options that exceed unattended first-admin creation', function (bool $hasActor, array $roles, bool $isActive, array $groupIds) {
    $actor = $hasActor ? User::query()->sole() : null;

    expect(fn () => app(CreateUserAction::class)->execute(
        $actor,
        'New',
        null,
        'new@example.test',
        null,
        'secret-password-123',
        $roles,
        isActive: $isActive,
        groupIds: $groupIds,
        shouldBootstrapSuperAdmin: true,
    ))->toThrow(LogicException::class, 'Initial super-admin setup requires unattended creation with only the reserved role.');

    expect(User::query()->count())->toBe(1);
})->with([
    'acting super-admin' => [true, [RoleEnum::SuperAdmin->value], true, []],
    'mixed roles' => [false, [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value], true, []],
    'group assignment' => [false, [RoleEnum::SuperAdmin->value], true, [1]],
    'inactive account' => [false, [RoleEnum::SuperAdmin->value], false, []],
]);

it('refuses an admin who promotes a user and keeps the user unchanged', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = assignTestRole(User::factory()->create(['first_name' => 'Before']), RoleEnum::Reader->value);

    expect(fn () => app(UpdateUserAction::class)->execute($admin, $target, 'After', $target->last_name, $target->email, $target->username, null, [RoleEnum::SuperAdmin->value], true))
        ->toThrow(ExclusiveSuperAdminException::class);

    $target->refresh();
    expect($target->first_name)->toBe('Before')
        ->and($target->getRoleNames()->all())->toBe([RoleEnum::Reader->value]);
});

it('refuses a group that gives a member super-admin next to a direct role', function () {
    $superAdmin = User::query()->sole();
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

    expect(fn () => app(SaveUserGroupAction::class)->execute($superAdmin, new UserGroup, 'mixed', null, [RoleEnum::SuperAdmin->value], [$member->id]))
        ->toThrow(ExclusiveSuperAdminException::class);

    expect(UserGroup::query()->where('name', 'mixed')->exists())->toBeFalse();
});

it('refuses an admin who deletes the group that withheld a member\'s super-admin bypass', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $mixedHolder = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $group = UserGroup::query()->create(['name' => 'readers']);
    mutateTestGroupAssignment($group->roles(), 'sync', Role::query()->where('name', RoleEnum::Reader->value)->pluck('id'));
    // Recreate an invalid legacy membership whose mixed roles suppress the bypass.
    $group->users()->newPivotStatement()->insert(['user_group_id' => $group->id, 'user_id' => $mixedHolder->id]);

    expect(fn () => app(DeleteUserGroupAction::class)->execute($admin, $group))
        ->toThrow(ExclusiveSuperAdminException::class);

    expect(UserGroup::query()->whereKey($group->id)->exists())->toBeTrue();
});

it('lets a trusted system write and a super-admin actor create a super-admin', function () {
    $superAdmin = User::query()->sole();

    $bySystem = app(CreateUserAction::class)->execute(null, 'System', null, 'system@example.test', null, 'secret-password-123', [RoleEnum::SuperAdmin->value]);
    $byActor = app(CreateUserAction::class)->execute($superAdmin, 'Actor', null, 'actor@example.test', null, 'secret-password-123', [RoleEnum::SuperAdmin->value]);

    expect($bySystem->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue()
        ->and($byActor->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});

it('answers a refused role write over HTTP as a form error on roles', function () {
    $superAdmin = User::query()->sole();
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

    // Past the form's own check: the group roles are valid alone, the member's direct role is not.
    $this->mock(SaveUserGroupAction::class)
        ->shouldReceive('execute')
        ->andThrow(new ExclusiveSuperAdminException('refused'));

    $this->actingAs($superAdmin)
        ->from(route('groups.index'))
        ->post(route('groups.store'), ['name' => 'mixed', 'roles' => [RoleEnum::Reader->value], 'users' => [$member->id]])
        ->assertSessionHasErrors('roles');
});

it('refuses an admin who deletes the role that withheld a member\'s super-admin bypass', function () {
    // An operator who may delete roles but holds no authority over super-admins.
    Role::query()->create(['name' => 'role-managers', 'guard_name' => 'web'])
        ->givePermissionTo(PermissionEnum::CanShowRoles->value, PermissionEnum::CanDeleteRoles->value);
    $operator = assignTestRole(User::factory()->create(), 'role-managers');
    $customRole = Role::query()->create(['name' => 'auditors', 'guard_name' => 'web']);
    $mixedHolder = insertMixedSuperAdminTestRoles(User::factory()->create(), 'auditors');

    $this->actingAs($operator)
        ->from(route('roles.index'))
        ->delete(route('roles.destroy', $customRole))
        ->assertSessionHasErrors('roles');

    expect(Role::query()->whereKey($customRole->id)->exists())->toBeTrue()
        ->and($mixedHolder->fresh()->hasRole('auditors'))->toBeTrue();
});

it('lets a super-admin delete that role', function () {
    $superAdmin = User::query()->sole();
    $customRole = Role::query()->create(['name' => 'auditors', 'guard_name' => 'web']);
    insertMixedSuperAdminTestRoles(User::factory()->create(), 'auditors');

    app(DeleteRoleAction::class)->execute($superAdmin, $customRole);

    expect(Role::query()->whereKey($customRole->id)->exists())->toBeFalse();
});

it('never counts a mixed holder as the remaining super-admin', function () {
    $lastEffective = User::query()->sole();
    insertMixedSuperAdminTestRoles(User::factory()->create(), RoleEnum::Reader->value);

    expect(fn () => app(UpdateUserAction::class)->execute(null, $lastEffective, $lastEffective->first_name, $lastEffective->last_name, $lastEffective->email, $lastEffective->username, null, [RoleEnum::Reader->value], true))
        ->toThrow(ValidationException::class);

    expect($lastEffective->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});

it('withholds the super-admin ceiling and break-glass from a mixed holder with a key', function () {
    $mixedHolder = insertMixedSuperAdminTestRoles(User::factory()->create(), RoleEnum::Reader->value);
    $superAdmin = User::query()->where('id', '!=', $mixedHolder->id)->sole();
    $permissions = app(EffectivePermissionResolverService::class);

    expect($permissions->isWithinOwnerCeiling($superAdmin, PermissionEnum::CanDeleteUsers->value))->toBeTrue()
        ->and($permissions->isWithinOwnerCeiling($mixedHolder, PermissionEnum::CanDeleteUsers->value))->toBeFalse()
        ->and(app(OidcBreakGlassPolicyService::class)->isBreakGlassAccount($mixedHolder))->toBeFalse();
});

it('checks the actor\'s policy again on the locked target, not only in the request', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    // The request saw a reader; by the time the action holds the lock the target is a super-admin.
    $target = assignTestRole(User::factory()->create(['first_name' => 'Before']), RoleEnum::SuperAdmin->value);

    expect(fn () => app(UpdateUserAction::class)->execute($admin, $target, 'After', $target->last_name, $target->email, $target->username, null, [RoleEnum::Reader->value], true))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteUserAction::class)->execute($target, $admin))
        ->toThrow(AuthorizationException::class);

    $target->refresh();
    expect($target->first_name)->toBe('Before')
        ->and($target->trashed())->toBeFalse()
        ->and($target->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});
