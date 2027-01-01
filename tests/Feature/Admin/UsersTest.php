<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Actions\SyncUserRolesAction;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Requests\StoreUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Notifications\ResetPasswordNotification;
use App\Services\ProjectPerimeterService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

function managedUser(RoleEnum $role = RoleEnum::Reader, array $attributes = []): User
{
    return assignTestRole(User::factory()->create($attributes), $role->value);
}

/**
 * @return array<string, mixed>
 */
function userPayload(array $overrides = []): array
{
    return [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'timezone' => 'UTC',
        'password' => 'correct-horse-battery',
        'roles' => [RoleEnum::Reader->value],
        'is_active' => true,
        ...$overrides,
    ];
}

it('keeps user pages away from a reader', function () {
    $reader = managedUser();
    $other = managedUser();

    $this->actingAs($reader)->get(route('users.index'))->assertForbidden();
    $this->actingAs($reader)->getJson(route('users.index'))->assertForbidden();
    $this->actingAs($reader)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($reader)->put(route('users.update', $other), userPayload())->assertForbidden();
    $this->actingAs($reader)->delete(route('users.destroy', $other))->assertForbidden();
    $this->actingAs($reader)->post(route('users.password-reset', $other))->assertForbidden();
});

it('lists users for an admin', function () {
    $admin = managedUser(RoleEnum::Admin);
    managedUser();

    $this->actingAs($admin)->get(route('users.index'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/index')
            ->has('users.data', 2)
            ->has('timezones')
            ->where('timezones', timezone_identifiers_list())
            ->where('roles', fn ($roles) => collect($roles)->pluck('name')->all() === [RoleEnum::Admin->value, RoleEnum::Reader->value]));
});

it('rejects the account owner\'s words when an admin creates or updates an account password', function () {
    $admin = managedUser(RoleEnum::Admin);
    $reader = managedUser();

    $this->actingAs($admin)->postJson(route('users.store'), userPayload(['password' => 'Grace-Hopper-1906!']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('access::passwords.context_specific'));

    // The new name counts, not only the stored one.
    $this->putJson(route('users.update', $reader), userPayload(['email' => $reader->email, 'password' => 'gR4ce_h0pper_1906']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('access::passwords.context_specific'));

    expect(User::query()->count())->toBe(2)
        ->and(Hash::check('password', $reader->refresh()->password))->toBeTrue();
});

it('does not check the signed-in admin\'s own words against another account\'s password', function () {
    $admin = managedUser(RoleEnum::Admin);
    $admin->forceFill(['first_name' => 'Margaret', 'last_name' => 'Hamilton'])->save();

    $this->actingAs($admin)->postJson(route('users.store'), userPayload(['password' => 'Margaret-Hamilton-1936']))
        ->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'grace@example.com')->exists())->toBeTrue();
});

it('reads the role catalogue once while rendering the user row policies', function () {
    $admin = managedUser(RoleEnum::Admin);
    User::factory()->count(12)->create()->each(fn (User $user) => assignTestRole($user, RoleEnum::Reader->value));

    $catalogueReads = 0;
    DB::listen(function ($query) use (&$catalogueReads): void {
        if (preg_match('/^select \* from ["`]roles["`] order by /i', $query->sql) === 1) {
            $catalogueReads++;
        }
    });

    $this->actingAs($admin)->get(route('users.index'))
        ->assertInertia(fn (Assert $page) => $page->has('users.data', 13)->where('users.data.0.can_update', true));

    expect($catalogueReads)->toBe(1);
});

it('reads the roles of the listed users in one batch however long the list is', function () {
    $admin = managedUser(RoleEnum::SuperAdmin);
    $countQueries = function (int $rows) use ($admin): int {
        app()->forgetScopedInstances();
        app(EffectivePermissionResolver::class)->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->actingAs($admin)->get(route('users.index', ['per_page' => 50]))
                ->assertInertia(fn (Assert $page) => $page->has('users.data', $rows)
                    ->where('users.data', fn ($users): bool => collect($users)->every(fn (array $user): bool => $user['can_update'] === true)));

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    };

    User::factory()->count(4)->create()->each(fn (User $user) => assignTestRole($user, RoleEnum::Reader->value));
    $shortList = $countQueries(5);

    User::factory()->count(40)->create()->each(fn (User $user) => assignTestRole($user, RoleEnum::Reader->value));

    expect($countQueries(45))->toBe($shortList);
});

it('persists and rejects timezone on the admin user form', function () {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload([
            'email' => 'timezone@example.com',
            'timezone' => 'America/New_York',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'));

    $created = User::query()->where('email', 'timezone@example.com')->sole();

    expect($created->timezone)->toBe('America/New_York');

    $this->actingAs($admin)
        ->from(route('users.index'))
        ->put(route('users.update', $created), userPayload([
            'email' => $created->email,
            'password' => '',
            'timezone' => 'Not/A_Zone',
        ]))
        ->assertSessionHasErrors('timezone');

    expect($created->refresh()->timezone)->toBe('America/New_York');
});

it('searches, sorts and paginates users', function () {
    $admin = managedUser(RoleEnum::Admin, ['first_name' => 'Zed', 'last_name' => 'Admin']);
    // Distinctive local-part: a short needle like `ada@` also matches Faker emails such as `jada@…`.
    $ada = managedUser(attributes: ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada.lovelace.search-probe@example.test']);
    managedUser(attributes: ['first_name' => 'Alan', 'last_name' => 'Turing']);

    $this->actingAs($admin)->get(route('users.index', ['search' => 'ada.lovelace.search-probe@', 'sort' => 'name', 'direction' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.name', 'Ada Lovelace')
            ->where('users.data.0.id', $ada->public_id)
            ->where('filters', ['search' => 'ada.lovelace.search-probe@', 'sort' => 'name', 'direction' => 'asc']));

    foreach (range(1, 8) as $index) {
        managedUser(attributes: ['first_name' => 'Zz', 'last_name' => "User {$index}"]);
    }

    $this->actingAs($admin)->get(route('users.index', ['sort' => 'name', 'direction' => 'asc', 'per_page' => 10]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 10)
            ->where('users.data.0.name', 'Ada Lovelace')
            ->where('users.meta.per_page', 10)
            ->where('users.meta.last_page', 2));

    $this->actingAs($admin)->get(route('users.index', ['per_page' => 7]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('users.meta.per_page', 20));
});

it('lets group managers search users for the group picker', function () {
    Role::create(['name' => 'group-keeper'])->givePermissionTo([PermissionEnum::CanShowGroups->value, PermissionEnum::CanCreateGroups->value, PermissionEnum::CanEditGroups->value, PermissionEnum::CanDeleteGroups->value]);
    $keeper = assignTestRole(User::factory()->create(), 'group-keeper');

    $this->actingAs($keeper)->get(route('users.index'))->assertForbidden();
    $this->actingAs($keeper)->getJson(route('users.index', ['search' => $keeper->email]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', $keeper->email)
        ->assertJsonPath('data.0.id', $keeper->public_id);
});

it('creates an unverified user with roles and sends the verification link', function () {
    Notification::fake();
    $this->actingAs(managedUser(RoleEnum::Admin))
        ->post(route('users.store'), userPayload())
        ->assertRedirect(route('users.index'));

    $user = User::query()->where('email', 'grace@example.com')->sole();

    expect($user->hasRole(RoleEnum::Reader->value))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->is_active)->toBeTrue();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
});

it('creates and updates users from role_ids and keeps the roles name alias', function () {
    $admin = managedUser(RoleEnum::Admin);
    $readerRoleId = (int) Role::query()->where('name', RoleEnum::Reader->value)->value('id');
    $adminRoleId = (int) Role::query()->where('name', RoleEnum::Admin->value)->value('id');

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload([
            'role_ids' => [$readerRoleId],
            'timezone' => 'Europe/Rome',
            'username' => 'grace_hopper',
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'grace-ids@example.com',
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'grace-ids@example.com')->sole();

    expect($user->hasRole(RoleEnum::Reader->value))->toBeTrue()
        ->and($user->timezone)->toBe('Europe/Rome')
        ->and($user->username)->toBe('grace_hopper')
        ->and($user->first_name)->toBe('Grace')
        ->and($user->last_name)->toBe('Hopper');

    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload([
            'email' => $user->email,
            'username' => $user->username,
            'password' => '',
            'roles' => [RoleEnum::Reader->value],
            'role_ids' => [$adminRoleId],
            'timezone' => 'America/New_York',
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->hasRole(RoleEnum::Admin->value))->toBeTrue()
        ->and($user->fresh()->hasRole(RoleEnum::Reader->value))->toBeFalse()
        ->and($user->fresh()->timezone)->toBe('America/New_York');
});

it('assigns groups by public UUID on the user drawer and keeps every create field', function () {
    $admin = managedUser(RoleEnum::Admin);
    $group = new UserGroup(['name' => 'viewers']);
    $group->save();
    mutateTestGroupAssignment($group->roles(), 'sync', Role::query()->where('name', RoleEnum::Reader->value)->pluck('id'));

    $assignableGroups = StoreUserRequest::assignableGroupOptionsFor($admin);
    expect(collect($assignableGroups)->pluck('id')->all())->toContain($group->public_id);

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload([
            'email' => 'grouped@example.com',
            'group_ids' => [$group->public_id],
            'roles' => [RoleEnum::Admin->value],
            'timezone' => 'UTC',
            'username' => 'grouped_user',
            'is_active' => true,
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'grouped@example.com')->sole();

    expect($user->groups()->pluck('user_groups.id')->all())->toBe([$group->id])
        ->and($user->hasRole(RoleEnum::Admin->value))->toBeTrue()
        ->and($user->username)->toBe('grouped_user')
        ->and($user->timezone)->toBe('UTC')
        ->and($user->is_active)->toBeTrue();

    $this->get(route('users.index', ['search' => $user->email]))
        ->assertInertia(fn (Assert $page) => $page->where('users.data.0.groups.0.id', $group->public_id));

    $this->putJson(route('users.update', $user), userPayload([
        'email' => $user->email,
        'username' => $user->username,
        'password' => '',
        'roles' => [RoleEnum::Admin->value],
        'group_ids' => [$group->id],
    ]))->assertJsonValidationErrors('group_ids.0');

    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload([
            'email' => $user->email,
            'username' => $user->username,
            'password' => '',
            'roles' => [RoleEnum::Admin->value],
            'group_ids' => [],
            'timezone' => 'UTC',
        ]))
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->groups()->pluck('user_groups.id')->all())->toBe([]);
});

it('lists assignable groups on the users index for the drawer', function () {
    $admin = managedUser(RoleEnum::Admin);
    $group = new UserGroup(['name' => 'ops']);
    $group->save();

    $this->actingAs($admin)->get(route('users.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/index')
            ->has('groups')
            ->where('groups', fn ($groups) => collect($groups)->contains(fn ($row) => $row['id'] === $group->public_id)));
});

it('keeps super-admin exclusive and lets other roles combine', function () {
    $superAdmin = managedUser(RoleEnum::SuperAdmin);

    $this->actingAs($superAdmin)
        ->post(route('users.store'), userPayload(['roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Admin->value]]))
        ->assertSessionHasErrors('roles');

    expect(User::query()->where('email', 'grace@example.com')->exists())->toBeFalse();

    $this->actingAs($superAdmin)
        ->post(route('users.store'), userPayload(['roles' => [RoleEnum::Admin->value, RoleEnum::Reader->value]]))
        ->assertSessionHasNoErrors();

    $this->actingAs($superAdmin)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::SuperAdmin->value, RoleEnum::Reader->value]]))
        ->assertSessionHasErrors('roles');
});

it('validates new users', function () {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)
        ->post(route('users.store'), userPayload(['email' => $admin->email, 'roles' => []]))
        ->assertSessionHasErrors(['email', 'roles']);
});

it('updates a user and keeps the password when empty', function () {
    $user = managedUser();
    $password = $user->password;
    $payload = userPayload(['password' => '', 'roles' => [RoleEnum::Admin->value]]);

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->put(route('users.update', $user->id), $payload)
        ->assertNotFound();
    $this->put(route('users.update', $user), $payload)
        ->assertRedirect(route('users.index'));

    $user->refresh();

    expect($user->name)->toBe('Grace Hopper')
        ->and($user->password)->toBe($password)
        ->and($user->getRoleNames()->all())->toBe([RoleEnum::Admin->value]);
});

it('revokes the target account credentials when an admin sets its password', function () {
    $admin = managedUser(RoleEnum::Admin);
    $user = managedUser();
    $credentials = recoveryCredentials($user);
    $register = app(RegisterBrowserSessionAction::class);
    $targetBrowser = $register->execute($user->id, now(), null, null, false);
    $adminBrowser = $register->execute($admin->id, now(), null, null, false);

    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload(['email' => $user->email]))
        ->assertRedirect(route('users.index'));

    expect(Hash::check('correct-horse-battery', $user->fresh()->password))->toBeTrue()
        ->and($credentials['key']->fresh()->revocationReason())->toBe(ApiKeyRevocationReasonEnum::Security)
        ->and($credentials['key']->fresh()->revoked_by)->toBe($admin->id)
        ->and($credentials['grant']->fresh()->revoked_at)->not->toBeNull()
        ->and($credentials['grant']->fresh()->revoked_by)->toBe($admin->id)
        ->and($credentials['otherKey']->fresh()->revoked_at)->toBeNull()
        ->and($targetBrowser->fresh()->revoked_at)->not->toBeNull()
        ->and($adminBrowser->fresh()->revoked_at)->toBeNull();
});

it('asks the user to verify an email an admin changed and always notifies the old address', function (bool $wasVerified) {
    Notification::fake();
    $user = managedUser();
    if (! $wasVerified) {
        $user->forceFill(['email_verified_at' => null])->save();
    }
    $this->actingAs(managedUser(RoleEnum::Admin));
    $update = fn (string $email) => $this
        ->put(route('users.update', $user), userPayload(['email' => $email, 'password' => '']))
        ->assertRedirect(route('users.index'));

    $oldEmail = $user->email;
    $update($oldEmail);

    expect($user->refresh()->hasVerifiedEmail())->toBe($wasVerified);
    Notification::assertNothingSent();

    $update('grace@example.com');

    expect($user->refresh()->email)->toBe('grace@example.com')
        ->and($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    // The old address hears of it too, as after the person's own change.
    Notification::assertSentOnDemandTimes(AccountConfirmationChangedNotification::class, 1);
    Notification::assertSentOnDemand(AccountConfirmationChangedNotification::class, fn ($notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === $oldEmail);
})->with([true, false]);

it('deactivates a user, who can then not log in', function () {
    $user = managedUser();
    $admin = managedUser(RoleEnum::Admin);
    $credentials = recoveryCredentials($user);

    $this->actingAs($admin)
        ->put(route('users.update', $user), userPayload(['email' => $user->email, 'password' => '', 'is_active' => false]))
        ->assertRedirect(route('users.index'));

    expect($user->fresh()->is_active)->toBeFalse()
        ->and($credentials['grant']->fresh()->revoked_by)->toBe($admin->id);

    auth()->logout();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('logs out a user who was deactivated while signed in', function () {
    $user = managedUser();
    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    $user->forceFill(['is_active' => false])->save();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('deletes a user', function () {
    $user = managedUser();

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->delete(route('users.destroy', $user))
        ->assertRedirect(route('users.index'));

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('releases the email and username of a deleted user', function () {
    $admin = managedUser(RoleEnum::Admin);
    $deleted = managedUser(RoleEnum::Reader, [
        'email' => 'released@example.com',
        'username' => 'released-user',
    ]);

    $this->actingAs($admin)->delete(route('users.destroy', $deleted))->assertRedirect(route('users.index'));

    $this->actingAs($admin)
        ->from(route('users.index'))
        ->post(route('users.store'), userPayload([
            'email' => 'released@example.com',
            'username' => 'released-user',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'));

    expect(User::query()->where('email', 'released@example.com')->sole()->trashed())->toBeFalse();
});

it('blocks deleting or deactivating yourself', function () {
    $admin = managedUser(RoleEnum::Admin);

    $this->actingAs($admin)->delete(route('users.destroy', $admin))->assertForbidden();
    $this->actingAs($admin)
        ->put(route('users.update', $admin), userPayload(['email' => $admin->email, 'roles' => [RoleEnum::Admin->value], 'is_active' => false]))
        ->assertSessionHasErrors('is_active');

    expect($admin->fresh()->is_active)->toBeTrue();
});

it('protects the last super-admin', function () {
    $superAdmin = managedUser(RoleEnum::SuperAdmin);
    managedUser(RoleEnum::SuperAdmin, ['is_active' => false]);

    // The inactive super-admin does not count: $superAdmin is the last one.
    $this->actingAs($superAdmin)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertSessionHasErrors('roles');

    expect($superAdmin->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();

    $second = User::factory()->create();
    app(ProjectPerimeterService::class)->asRecipient($superAdmin, fn () => app(SyncUserRolesAction::class)
        ->execute($second, [RoleEnum::SuperAdmin->value]));

    $this->actingAs($second)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertSessionHasNoErrors();

    expect($superAdmin->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();

    $this->actingAs($second)->delete(route('users.destroy', $second))->assertForbidden();
});

it('lets only a super-admin manage super-admins', function () {
    $admin = managedUser(RoleEnum::Admin);
    $superAdmin = managedUser(RoleEnum::SuperAdmin);
    $reader = managedUser();

    $this->actingAs($admin)
        ->put(route('users.update', $superAdmin), userPayload(['email' => $superAdmin->email, 'roles' => [RoleEnum::Admin->value]]))
        ->assertForbidden();
    $this->actingAs($admin)->delete(route('users.destroy', $superAdmin))->assertForbidden();
    $this->actingAs($admin)
        ->put(route('users.update', $reader), userPayload(['email' => $reader->email, 'roles' => [RoleEnum::SuperAdmin->value]]))
        ->assertSessionHasErrors('roles.0');
    $this->actingAs($admin)
        ->put(route('users.update', $admin), userPayload(['email' => $admin->email, 'roles' => [RoleEnum::SuperAdmin->value]]))
        ->assertSessionHasErrors('roles.0');

    expect($reader->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
});

it('sends a password-reset email through Fortify', function () {
    Notification::fake();
    $user = managedUser();

    $this->actingAs(managedUser(RoleEnum::Admin))
        ->post(route('users.password-reset', $user))
        ->assertRedirect();

    Notification::assertSentTo($user, ResetPasswordNotification::class);
});

it('splits user permissions per operation, as in externa-core', function () {
    Role::create(['name' => 'user-viewer'])->givePermissionTo(PermissionEnum::CanShowUsers->value);
    // The editor also holds can-show-projects: it may only manage users whose roles (here
    // reader) it could grant itself (#151).
    Role::create(['name' => 'user-editor'])->givePermissionTo([PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value, PermissionEnum::CanShowProjects->value]);
    $viewer = assignTestRole(User::factory()->create(), 'user-viewer');
    $editor = assignTestRole(User::factory()->create(), 'user-editor');
    $target = managedUser();

    $this->actingAs($viewer)->get(route('users.index'))->assertOk();
    $this->actingAs($viewer)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($viewer)->put(route('users.update', $target), userPayload(['email' => $target->email]))->assertForbidden();

    $this->actingAs($editor)->post(route('users.store'), userPayload())->assertForbidden();
    $this->actingAs($editor)->delete(route('users.destroy', $target))->assertForbidden();
    $this->actingAs($editor)
        ->put(route('users.update', $target), userPayload(['email' => $target->email, 'password' => '']))
        ->assertRedirect(route('users.index'));

    expect($target->fresh()->first_name)->toBe('Grace');
});

it('lists the roles the user may grant for the role picker', function () {
    $admin = managedUser(RoleEnum::Admin);

    $response = $this->actingAs($admin)->getJson(route('users.assignable-roles'))->assertOk();

    expect(array_keys($response->json()))->toBe(['data', 'links', 'meta'])
        ->and($response->json('meta.last_page'))->toBe(1);

    $names = collect($this->actingAs($admin)->getJson(route('users.assignable-roles'))->json('data'))->pluck('name');
    expect($names)->not->toContain(RoleEnum::SuperAdmin->value)
        ->and(collect($this->actingAs($admin)->getJson(route('users.assignable-roles', ['search' => 'read']))->json('data'))->pluck('name')->all())
        ->toBe([RoleEnum::Reader->value]);

    $this->actingAs(managedUser())->getJson(route('users.assignable-roles'))->assertForbidden();
});

it('sends one breach range request per password when an admin creates or updates a user', function () {
    app(SettingsRepositoryService::class)->save(['breach_check' => true]);
    Http::fake(['https://api.pwnedpasswords.com/range/*' => Http::response('')]);
    $admin = managedUser(RoleEnum::Admin);
    $reader = managedUser();

    $this->actingAs($admin)->post(route('users.store'), userPayload())->assertSessionHasNoErrors();
    Http::assertSentCount(1);

    $this->put(route('users.update', $reader), userPayload(['email' => $reader->email, 'password' => 'another-long-passphrase']))
        ->assertSessionHasNoErrors();
    Http::assertSentCount(2);
});

it('answers 422, not 500, when a name used for the password words is not a string', function () {
    $this->actingAs(managedUser(RoleEnum::Admin))
        ->postJson(route('users.store'), userPayload(['last_name' => ['Hopper'], 'email' => ['grace@example.com']]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['last_name', 'email']);
});

it('stores a name without the characters that reverse how it reads', function () {
    $user = User::factory()->create(['first_name' => "\u{202E}eliT", 'last_name' => "\u{2066}live\u{2069} עברית"]);

    expect($user->fresh()->name)->toBe('eliT live עברית');
});
