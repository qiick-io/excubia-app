<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Prompts\Prompt;

/**
 * After the first owner exists, the CLI uses the same password gate as the local seeder. On a
 * fresh instance the command refuses and points at the browser setup link.
 */
beforeEach(function () {
    Http::fake();

    // Simulating a server makes Laravel's test harness treat the command as non-interactive.
    Prompt::fallbackWhen(true);
});

it('refuses excubia:create-user on a fresh instance until the setup link is used', function () {
    expect(User::query()->exists())->toBeFalse();

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
    ])
        ->expectsOutputToContain('excubia:setup-link')
        ->assertFailed();

    expect(User::query()->exists())->toBeFalse();
});

it('refuses the known default password from excubia:create-user on a server', function (string $password) {
    User::factory()->create();
    app()['env'] = 'production';
    app(SettingsRepositoryService::class)->save(['password_policy' => 'strong']);

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
    ])
        ->expectsQuestion('Password', $password)
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->expectsOutputToContain('must not be the known default')
        ->assertFailed();

    expect(User::query()->where('email', 'ada@example.com')->exists())->toBeFalse();
})->with(['password', 'PASSWORD']);

it('refuses a weak password from excubia:create-user on a server', function () {
    User::factory()->create();
    app()['env'] = 'production';
    app(SettingsRepositoryService::class)->save(['password_policy' => 'strong']);

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
    ])
        ->expectsQuestion('Password', 'short')
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->expectsOutputToContain('does not meet the password policy')
        ->assertFailed();

    expect(User::query()->where('email', 'ada@example.com')->exists())->toBeFalse();
});

it('refuses the new account\'s name from excubia:create-user on a server', function () {
    User::factory()->create();
    app()['env'] = 'production';
    app(SettingsRepositoryService::class)->save(['password_policy' => 'strong']);

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
    ])
        ->expectsQuestion('Password', 'Lovelace-1815-1852!')
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->expectsOutputToContain(__('access::passwords.context_specific'))
        ->assertFailed();

    expect(User::query()->where('email', 'ada@example.com')->exists())->toBeFalse();
});

it('accepts a strong password from excubia:create-user on a server after setup is closed', function () {
    Notification::fake();
    $this->seed(PermissionSeeder::class);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    app()['env'] = 'production';
    app(SettingsRepositoryService::class)->save(['password_policy' => 'strong']);

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
    ])
        ->expectsQuestion('Password', 'V3ry-Str0ng-Passphrase-2026')
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->assertSuccessful();

    $user = User::query()->where('email', 'ada@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
});

it('reports a clean error when asked to provision another super-admin', function () {
    $this->seed(PermissionSeeder::class);
    $existingAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $activityCount = Activity::query()->count();
    $this->assertDatabaseMissing('access_locks', ['name' => 'instance_super_admin_bootstrapped']);

    $this->artisan('excubia:create-user', [
        '--first-name' => 'Ada',
        '--last-name' => 'Lovelace',
        '--email' => 'ada@example.com',
        '--role' => RoleEnum::SuperAdmin->value,
    ])
        ->expectsQuestion('Password', 'V3ry-Str0ng-Passphrase-2026')
        ->expectsOutputToContain('Instance super-admin setup is already complete.')
        ->expectsOutputToContain('https://github.com/qiick-io/excubia-app/blob/develop/docs/self-hosting.md#recover-super-admin-access')
        ->assertFailed();

    expect(User::query()->sole()->id)->toBe($existingAdmin->id)
        ->and(Activity::query()->count())->toBe($activityCount);
    $this->assertDatabaseMissing('access_locks', ['name' => 'instance_super_admin_bootstrapped']);
});
