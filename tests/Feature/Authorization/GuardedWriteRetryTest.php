<?php

declare(strict_types=1);

use App\Actions\DeleteRoleAction;
use App\Actions\SaveUserGroupAction;
use App\Actions\UpdateUserAction;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/*
 * MySQL ends one of two deadlocked writers and expects it to try again. The retry must save what
 * was asked, not report success over a model that only looks saved.
 */

beforeEach(function (): void {
    // Laravel retries only the outermost transaction, so these tests leave the one that wraps a test.
    DB::rollBack();
    $this->seed(PermissionSeeder::class);
    $this->owner = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
});

afterEach(function (): void {
    // The rows above are committed: the next test migrates again.
    RefreshDatabaseState::$migrated = false;
    DB::beginTransaction();
});

/** The first statement that matches, once one matched `$after`, fails as MySQL reports a deadlock. */
function deadlockGuardedWriteOnce(string $pattern, string $after = '/^/'): stdClass
{
    $deadlock = (object) ['count' => 0, 'isArmed' => false];
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($pattern, $after, $deadlock): void {
        $deadlock->isArmed = $deadlock->isArmed || preg_match($after, $query) === 1;

        if ($deadlock->isArmed && $deadlock->count === 0 && preg_match($pattern, $query) === 1) {
            $deadlock->count++;

            throw new QueryException('testing', $query, $bindings, new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    return $deadlock;
}

it('stores the new values of a user after a deadlock behind the save', function (): void {
    $user = assignTestRole(User::factory()->create(['first_name' => 'Before']), RoleEnum::Reader->value);
    $deadlock = deadlockGuardedWriteOnce('/^(insert into|delete from) .model_has_roles./');

    app(UpdateUserAction::class)->execute($this->owner, $user, 'After', 'Name', 'after@example.test', $user->username, null, [RoleEnum::Admin->value], true);

    $stored = User::query()->findOrFail($user->id);
    expect($deadlock->count)->toBe(1)
        ->and($stored->first_name)->toBe('After')
        ->and($stored->email)->toBe('after@example.test')
        ->and($stored->getRoleNames()->all())->toBe([RoleEnum::Admin->value]);
});

it('stores a group after a deadlock behind the save', function (bool $isNew): void {
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $save = fn (UserGroup $group, string $name, array $roles): UserGroup => app(SaveUserGroupAction::class)->execute($this->owner, $group, $name, null, $roles, [$member->id]);
    $group = $isNew ? new UserGroup : $save(new UserGroup, 'Before', []);
    $deadlock = deadlockGuardedWriteOnce('/^insert into .user_group_role./');

    $saved = $save($group, 'After', [RoleEnum::Reader->value]);

    expect($deadlock->count)->toBe(1)
        ->and(UserGroup::query()->pluck('name')->all())->toBe(['After'])
        ->and($saved->is(UserGroup::query()->sole()))->toBeTrue()
        ->and($saved->users()->pluck('users.id')->all())->toBe([$member->id]);
})->with(['new' => true, 'existing' => false]);

it('deletes a role after a deadlock behind the delete', function (): void {
    $role = Role::query()->create(['name' => 'temporary', 'guard_name' => 'web']);
    $deadlock = deadlockGuardedWriteOnce('/^select .* from .users./', after: '/^delete from .roles./');

    app(DeleteRoleAction::class)->execute($this->owner, $role);

    expect($deadlock->count)->toBe(1)->and(Role::query()->where('name', 'temporary')->exists())->toBeFalse();
});
