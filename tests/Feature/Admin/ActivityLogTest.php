<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Audit\Audit;

/**
 * Activity log copied from externa-core: what admins change is logged with them as causer,
 * and the `/activity-logs` page sits behind `activity.view`.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
});

function activityActor(RoleEnum $role = RoleEnum::SuperAdmin): User
{
    return assignTestRole(User::factory()->create(), $role->value);
}

function latestActivity(string $event, ?string $subjectType = null): Activity
{
    return Activity::query()
        ->where('event', $event)
        ->when($subjectType !== null, fn ($query) => $query->where('subject_type', $subjectType))
        ->latest('id')
        ->firstOrFail();
}

it('keeps the activity log behind activity.view', function () {
    $this->get(route('activity-logs.index'))->assertRedirect(route('login'));

    $this->actingAs(activityActor(RoleEnum::Reader))->get(route('activity-logs.index'))->assertForbidden();
});

it('shows the activity log to admins and super-admins', function (RoleEnum $role) {
    $this->actingAs(activityActor($role))->get(route('activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/activity-logs/index')
            ->has('activityLogs.data')
            ->where('logNames', ['default', 'auth', 'settings'])
            ->where('events', fn ($events) => collect($events)->contains('settings_updated')));
})->with([RoleEnum::Admin, RoleEnum::SuperAdmin]);

it('shows the activity log to a custom role with activity.view', function () {
    Role::create(['name' => 'auditor'])->givePermissionTo(PermissionEnum::CanShowActivityLogs->value);

    $this->actingAs(assignTestRole(User::factory()->create(), 'auditor'))
        ->get(route('activity-logs.index'))
        ->assertOk();
});

it('keeps package attribution out of the expanded-row meta so empty logs show no field changes', function () {
    $admin = activityActor();
    activity()->causedBy($admin)->log('Browser check');

    $this->actingAs($admin)->get(route('activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/activity-logs/index')
            ->where('activityLogs.data.0.description', 'Browser check')
            ->where('activityLogs.data.0.changes', [])
            ->where('activityLogs.data.0.properties.meta', [])
            // F8: the row key is public_id, never the internal bigint.
            ->where('activityLogs.data.0.public_id', fn ($publicId) => is_string($publicId) && Str::isUuid($publicId))
            ->where('activityLogs.data.0', fn ($row) => ! array_key_exists('id', collect($row)->all())));
});

it('shares the activity sidebar module and its permission with allowed users only', function () {
    $this->actingAs(activityActor(RoleEnum::Admin))->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('projectSettings.sidebarModules.5', ['id' => 'activity', 'enabled' => true, 'locked' => false])
            ->where('auth.permissions', fn ($permissions) => collect($permissions)->contains(PermissionEnum::CanShowActivityLogs->value)));

    $this->actingAs(activityActor(RoleEnum::Reader))->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.permissions', fn ($permissions) => ! collect($permissions)->contains(PermissionEnum::CanShowActivityLogs->value)));
});

it('logs user creation, updates, role changes and deletion with the acting user', function () {
    $admin = activityActor(RoleEnum::Admin);

    $this->actingAs($admin)->post(route('users.store'), [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'timezone' => 'UTC',
        'password' => 'correct-horse-battery',
        'roles' => [RoleEnum::Reader->value],
        'is_active' => true,
    ])->assertRedirect(route('users.index'));

    $user = User::query()->where('email', 'grace@example.com')->sole();
    $created = latestActivity('created', $user->getMorphClass());

    expect($created->causer_id)->toBe((string) $admin->id)
        ->and($created->subject_id)->toBe((string) $user->id)
        ->and($created->attribute_changes['attributes']['email'])->toBe('grace@example.com')
        // The secret floor (qiick/laravel-audit): the change is logged, never the value.
        ->and($created->attribute_changes['attributes']['password'])->toBe('[redacted]')
        ->and(latestActivity('roles_synced')->properties['role_names'])->toBe([RoleEnum::Reader->value]);

    $this->actingAs($admin)->put(route('users.update', $user), [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'timezone' => 'Europe/Rome',
        'roles' => [RoleEnum::Admin->value],
        'is_active' => false,
    ])->assertRedirect(route('users.index'));

    $updated = latestActivity('updated', $user->getMorphClass());
    $rolesSynced = latestActivity('roles_synced');

    expect($updated->causer_id)->toBe((string) $admin->id)
        ->and($updated->attribute_changes['attributes']['is_active'])->toBeFalse()
        ->and($updated->attribute_changes['old']['is_active'])->toBeTrue()
        ->and($rolesSynced->causer_id)->toBe((string) $admin->id)
        ->and($rolesSynced->properties['role_names'])->toBe([RoleEnum::Admin->value]);

    $this->actingAs($admin)->delete(route('users.destroy', $user))->assertRedirect(route('users.index'));

    // Erasure soft-deletes quietly so SoftDeletes cannot leave a fresh `deleted` row
    // with the request IP after the audit scrub (#381). Completion is the trail.
    expect(Activity::query()->where('event', ActivityEventEnum::Deleted->value)->count())->toBe(0)
        ->and(latestActivity(ActivityEventEnum::ErasureCompleted->value))
        ->causer_id->toBeNull()
        ->description->toBe('User erased');
});

it('logs group changes with their members and roles', function () {
    $admin = activityActor(RoleEnum::Admin);
    $member = activityActor(RoleEnum::Reader);

    $this->actingAs($admin)->post(route('groups.store'), [
        'name' => 'viewers',
        'roles' => [RoleEnum::Reader->value],
        'users' => [$member->id],
    ])->assertRedirect(route('groups.index'));

    $group = UserGroup::query()->where('name', 'viewers')->sole();

    expect(latestActivity('created', $group->getMorphClass()))
        ->causer_id->toBe((string) $admin->id)
        ->and(latestActivity('created', $group->getMorphClass())->attribute_changes['attributes'])->not->toHaveKey('id')
        ->and(latestActivity('group-membership')->properties['public_id'])->toBe($group->public_id)
        ->and(latestActivity('members_synced')->properties['user_public_ids'])->toBe([$member->public_id])
        ->and(latestActivity('members_synced')->properties['public_id'])->toBe($group->public_id)
        ->and(latestActivity('roles_synced', $group->getMorphClass())->properties['role_names'])->toBe([RoleEnum::Reader->value]);

    $this->actingAs($admin)->put(route('groups.update', $group), [
        'name' => 'readers',
        'roles' => [],
        'users' => [],
    ])->assertRedirect(route('groups.index'));

    $updated = latestActivity('updated', $group->getMorphClass());

    expect($updated->attribute_changes['attributes']['name'])->toBe('readers')
        ->and($updated->attribute_changes['old']['name'])->toBe('viewers')
        ->and(latestActivity('members_synced')->properties['user_public_ids'])->toBe([]);

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect(route('groups.index'));

    $deleted = latestActivity('deleted', $group->getMorphClass());
    expect($deleted->causer_id)->toBe((string) $admin->id)
        ->and($deleted->properties['public_id'])->toBe($group->public_id);
});

it('logs role changes with their permissions', function () {
    $owner = activityActor();

    $this->actingAs($owner)->post(route('roles.store'), [
        'name' => 'operator',
        'permissions' => [PermissionEnum::CanShowProjects->value, PermissionEnum::CanRunChecks->value],
    ])->assertRedirect(route('roles.index'));

    $role = Role::findByName('operator');

    expect(latestActivity('created', $role->getMorphClass()))
        ->causer_id->toBe((string) $owner->id)
        ->and(latestActivity('permissions_synced')->properties['permission_names'])->toBe(['can-run-checks', 'can-show-projects']);

    $this->actingAs($owner)->put(route('roles.update', $role), [
        'name' => 'runner',
        'permissions' => [PermissionEnum::CanRunChecks->value],
    ])->assertRedirect(route('roles.index'));

    expect(latestActivity('updated', $role->getMorphClass())->attribute_changes['attributes']['name'])->toBe('runner')
        ->and(latestActivity('permissions_synced')->properties['permission_names'])->toBe(['can-run-checks']);

    $this->actingAs($owner)->delete(route('roles.destroy', $role))->assertRedirect(route('roles.index'));

    expect(latestActivity('deleted', $role->getMorphClass())->causer_id)->toBe((string) $owner->id);
});

it('logs every project settings section with the saved keys', function (string $route, array $payload, string $section) {
    $owner = activityActor();

    $this->actingAs($owner)->put(route($route), $payload)->assertSessionHasNoErrors();

    $activity = latestActivity('settings_updated');

    expect($activity->log_name)->toBe('settings')
        ->and($activity->causer_id)->toBe((string) $owner->id)
        ->and($activity->properties['section'])->toBe($section)
        ->and($activity->properties['keys'])->toContain(array_key_first($payload));
})->with([
    'general' => ['project.update', ['app_name' => 'Acme', 'reports_kept_per_project' => 10, 'stale_after_hours' => 12, 'pennant_stale_after_days' => 30, 'runtime_retention_days' => 14, 'exceptions_retention_days' => 90, 'activity_keep_latest' => 10000, 'activity_retention_days' => 365, 'activity_max_rows' => ''], 'general'],
    'localization' => ['project.localization.update', ['default_language' => 'de'], 'localization'],
    'authentication & security' => ['project.security.update', ['password_policy' => 'strong', 'breach_check' => '0', 'login_max_attempts' => 3, 'two_factor_required' => '0'], 'security'],
    'appearance' => ['appearance.update', ['default_appearance' => 'dark'], 'appearance'],
    'sidebar' => ['appearance.sidebar.update', ['sidebar_modules' => json_encode([['id' => 'dashboard', 'enabled' => true]])], 'sidebar'],
]);

it('never logs the OIDC client secret', function () {
    $owner = activityActor();
    $payload = [
        'password_policy' => 'strong',
        'breach_check' => '0',
        'login_max_attempts' => 3,
        'two_factor_required' => '0',
        'oidc_enabled' => '1',
        'oidc_issuer' => 'https://id.example.com',
        'oidc_client_id' => 'excubia',
        'oidc_client_secret' => 'super-secret-value',
    ];

    $this->actingAs($owner)->put(route('project.security.update'), $payload)->assertSessionHasNoErrors();

    $activity = latestActivity('settings_updated');

    expect($activity->properties['secret_update_present'])->toBeTrue()
        ->and(json_encode(Activity::query()->get()->toArray()))->not->toContain('super-secret-value');

    $this->actingAs($owner)->put(route('project.security.update'), [...$payload, 'oidc_client_secret' => '']);

    expect(latestActivity('settings_updated')->properties['secret_update_present'])->toBeFalse();
});

it('logs logins, logouts and failed logins', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'wrong-password']);

    $failed = latestActivity('failed');

    expect($failed->log_name)->toBe('auth')
        ->and($failed->causer_id)->toBeNull()
        ->and($failed->properties['identifier'])->toBe('ada@example.com')
        ->and(json_encode($failed->properties))->not->toContain('wrong-password');

    $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password']);

    expect(latestActivity('login'))->causer_id->toBe((string) $user->id)->log_name->toBe('auth')
        ->and(latestActivity('login')->properties['ip'])->toBe('127.0.0.1');

    $this->post(route('logout'));

    expect(latestActivity('logout')->causer_id)->toBe((string) $user->id);
});

it('filters the activity log by user, action, log, date and search', function () {
    $owner = activityActor();
    $other = activityActor(RoleEnum::Admin);

    activity()->causedBy($owner)->event('settings_updated')->useLog('settings')->log('Project settings updated');
    activity()->causedBy($other)->event('login')->useLog('auth')->log('User logged in');
    Carbon::setTestNow(now()->subDays(10));
    activity()->causedBy($other)->event('logout')->useLog('auth')->log('User logged out');
    Carbon::setTestNow();

    $descriptions = fn (array $query) => fn (Assert $page) => $page
        ->where('activityLogs.data', fn ($rows) => collect($rows)->pluck('description')->sort()->values()->all() === $query['expected']);

    $cases = [
        [['user_ids' => [strtoupper($other->public_id)]], ['User logged in', 'User logged out']],
        [['user_ids' => [$other->public_id]], ['User logged in', 'User logged out']],
        [['user_id' => $owner->public_id], ['Project settings updated']],
        [['event' => 'login'], ['User logged in']],
        [['log_name' => 'settings'], ['Project settings updated']],
        [['log_name' => 'auth', 'date_from' => now()->subDay()->toDateString()], ['User logged in']],
        [['log_name' => 'auth', 'date_to' => now()->subDays(5)->toDateString()], ['User logged out']],
        [['search' => 'logged out'], ['User logged out']],
    ];

    foreach ($cases as [$filters, $expected]) {
        $this->actingAs($owner)->get(route('activity-logs.index', $filters))
            ->assertOk()
            ->assertInertia($descriptions(['expected' => $expected]));
    }

    $this->actingAs($owner)->get(route('activity-logs.index', ['user_ids' => [$other->public_id]]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.user_ids', [$other->public_id])
            ->where('users', [['id' => $other->public_id, 'name' => $other->name, 'email' => $other->email]])
            ->where('activityLogs.data.0.causer.email', $other->email));

    $this->getJson(route('activity-logs.index', ['user_ids' => [$other->id]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_ids.0');
});

it('ignores an unknown action filter', function () {
    $this->actingAs(activityActor())->get(route('activity-logs.index', ['event' => 'ai_prompt']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.event', ''));
});

it('logs a package erasure proof with a translated event type', function (): void {
    $entry = activity()->event('updated')->log('Audit label fixture');

    expect($entry)->not->toBeNull();

    $entry->getConnection()->transaction(fn () => Audit::recordErasure([$entry->public_id]));

    $proofEvent = Activity::query()->where('is_erasure_record', true)->sole()->event;

    expect($this->recordedActivityEvents)->toHaveKey($proofEvent);
});
