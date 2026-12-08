<?php

declare(strict_types=1);

namespace Tests\BrowserParity;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Seeder;

/** Provides stable, synthetic records for the fleet's rendered browser contract. */
final class RenderedUiParitySeeder extends Seeder
{
    public const string ADMIN_EMAIL = 'admin@example.test';

    public const string KEY_NAME = 'Parity integration';

    public const string ROLE_NAME = 'Parity reader';

    public function run(): void
    {
        $this->call(PermissionSeeder::class);
        $admin = User::factory()->create([
            'first_name' => 'Ada',
            'last_name' => 'Admin',
            'email' => self::ADMIN_EMAIL,
            'locale' => 'en',
            'timezone' => 'America/New_York',
        ]);
        assignTestRole($admin, RoleEnum::SuperAdmin->value);
        User::factory()->create([
            'first_name' => 'Sam',
            'last_name' => 'Reader',
            'email' => 'reader@example.test',
            'locale' => 'en',
            'timezone' => 'America/New_York',
        ]);
        Role::query()->create(['name' => self::ROLE_NAME, 'guard_name' => 'web']);
    }

    /** Keep the populated state separate so the same setup also proves the real empty state. */
    public static function seedApiKey(User $admin): void
    {
        ApiKey::factory()->for($admin, 'owner')->create([
            'name' => self::KEY_NAME,
            'key_prefix' => 'exc_test_Sample01',
            'key_hash' => hash('sha256', 'parity fixture'),
            'scopes' => [ApiKeyScopeEnum::ProjectsRead->value],
            'last_used_at' => now()->subDay(),
            'expires_at' => now()->addDays(30),
        ]);
    }
}
