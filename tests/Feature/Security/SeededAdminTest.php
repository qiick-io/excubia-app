<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\CreateSuperAdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Qiick\Access\EffectivePermissionResolver;

/**
 * The initial super-admin follows the AI-first first-owner rule: production and staging use
 * the browser setup link. Local and testing may seed from .env when the password is set, is
 * not the known default and meets the password policy. An existing account is never rewritten.
 */
beforeEach(function () {
    Http::fake();

    $this->seed(PermissionSeeder::class);

    config([
        'super_admin.first_name' => 'Super',
        'super_admin.last_name' => 'Admin',
        'super_admin.email' => 'superadmin@example.com',
        'super_admin.password' => 'password',
    ]);
});

/**
 * Run the assertions as a server with the default strong password policy.
 */
function configureInitialSuperAdminServer(): void
{
    app()['env'] = 'production';
    app(SettingsRepositoryService::class)->save(['password_policy' => 'strong']);
}

it('skips the seeded super admin outside local and testing', function () {
    configureInitialSuperAdminServer();
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->expectsOutputToContain('excubia:setup-link')
        ->assertSuccessful();

    expect(User::query()->exists())->toBeFalse();
});

it('leaves an existing user untouched when seeding in production', function () {
    configureInitialSuperAdminServer();
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);

    $existing = User::factory()->create([
        'email' => 'superadmin@example.com',
        'first_name' => 'Existing',
        'last_name' => 'Operator',
        'password' => 'original-secret-password',
        'is_active' => false,
        'email_verified_at' => null,
    ]);
    assignTestRole($existing, RoleEnum::Admin->value);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->assertSuccessful();

    $existing->refresh();

    expect(User::query()->count())->toBe(1)
        ->and($existing->first_name)->toBe('Existing')
        ->and($existing->last_name)->toBe('Operator')
        ->and($existing->is_active)->toBeFalse()
        ->and($existing->email_verified_at)->toBeNull()
        ->and(Hash::check('original-secret-password', $existing->password))->toBeTrue()
        ->and($existing->hasRole(RoleEnum::Admin->value))->toBeTrue()
        ->and($existing->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
});

it('skips the local seeded admin with the known default password', function () {
    config(['super_admin.password' => 'password']);

    $this->seed(CreateSuperAdminSeeder::class);

    expect(User::query()->exists())->toBeFalse();
});

it('creates a verified active super admin locally with a strong password', function () {
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->assertSuccessful();

    $user = User::query()->sole();

    expect($user->email)->toBe('superadmin@example.com')
        ->and($user->first_name)->toBe('Super')
        ->and($user->is_active)->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(app(EffectivePermissionResolver::class)->isSuperAdmin($user))->toBeTrue()
        ->and($user->groups()->where('is_instance', true)->exists())->toBeTrue()
        ->and(Hash::check('V3ry-Str0ng-Passphrase-2026', $user->password))->toBeTrue();

    $this->assertDatabaseHas('activity_log', ['event' => 'role-sync', 'log_name' => 'access']);
    expect(Activity::query()->where('event', 'roles_synced')->sole()->properties['role_names'])->toBe([RoleEnum::SuperAdmin->value]);
});

it('warns and rolls back initial seeding for a new email once an administrator exists', function () {
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);
    $this->seed(CreateSuperAdminSeeder::class);
    $firstAdmin = User::query()->sole();
    $activityCount = Activity::query()->count();
    config(['super_admin.email' => 'second-admin@example.test']);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->expectsOutputToContain('Skipped the initial super-admin because instance super-admin setup is already complete.')
        ->assertSuccessful();

    expect(User::query()->sole()->id)->toBe($firstAdmin->id)
        ->and(Activity::query()->count())->toBe($activityCount);
});

it('skips initial seeding without writing a bootstrap marker when a legacy admin has a direct role', function () {
    $existingAdmin = assignTestRole(User::factory()->create(['email' => 'legacy-admin@example.test']), RoleEnum::SuperAdmin->value);
    $activityCount = Activity::query()->count();
    $this->assertDatabaseMissing('access_locks', ['name' => 'instance_super_admin_bootstrapped']);
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->expectsOutputToContain('Skipped the initial super-admin because instance super-admin setup is already complete.')
        ->assertSuccessful();

    expect(User::query()->sole()->id)->toBe($existingAdmin->id)
        ->and($existingAdmin->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue()
        ->and(Activity::query()->count())->toBe($activityCount);
    $this->assertDatabaseMissing('access_locks', ['name' => 'instance_super_admin_bootstrapped']);
});

it('creates the seeded super admin even when a soft-deleted user held the email', function () {
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);
    $deleted = User::factory()->create(['email' => 'superadmin@example.com']);
    app(DeleteUserAction::class)->execute($deleted);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->assertSuccessful();

    expect(User::query()->count())->toBe(1)
        ->and(User::withTrashed()->findOrFail($deleted->id)->email)->not->toBe('superadmin@example.com');
});

it('stores the seeded admin password as an Argon2id hash', function () {
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);

    $this->seed(CreateSuperAdminSeeder::class);

    expect(password_get_info(User::query()->sole()->password)['algoName'])->toBe('argon2id');
});

it('enforces the minimum length even for the local seeded admin', function () {
    config(['super_admin.password' => 'juniper']);

    $this->seed(CreateSuperAdminSeeder::class);

    expect(User::query()->exists())->toBeFalse();
});

it('leaves an existing user untouched when re-seeding locally', function () {
    config(['super_admin.password' => 'V3ry-Str0ng-Passphrase-2026']);
    $existing = User::factory()->create([
        'email' => 'superadmin@example.com',
        'first_name' => 'Existing',
        'is_active' => false,
        'email_verified_at' => null,
    ]);

    $this->seed(CreateSuperAdminSeeder::class);
    $existing->refresh();

    expect(User::query()->count())->toBe(1)
        ->and($existing->first_name)->toBe('Existing')
        ->and($existing->is_active)->toBeFalse()
        ->and($existing->email_verified_at)->toBeNull()
        ->and($existing->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
});

it('ships .env.example without an initial super-admin password', function () {
    expect(file_get_contents(base_path('.env.example')))->toMatch('/^INITIAL_SUPER_ADMIN_PASSWORD=$/m');
});
