<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\CreateUserAction;
use App\Enums\RoleEnum;
use App\Exceptions\InstanceSuperAdminAlreadyBootstrappedException;
use App\Models\User;
use App\Services\InitialSuperAdminPasswordService;
use Illuminate\Database\Seeder;

/**
 * Seeds a development or test super-admin from config/super_admin.php.
 *
 * Fresh production and staging instances create the first owner only through the browser
 * setup link (`excubia:setup-link`). This seeder runs only in `local` and `testing`, and only
 * when the password from .env is set, is not the known default and meets Password::defaults().
 * A skipped seed always says which condition failed. It never rewrites an existing user.
 */
class CreateSuperAdminSeeder extends Seeder
{
    /** The environments where the example admin is expected (SystemHealthService). */
    public const ENVIRONMENTS = ['local', 'testing'];

    public function run(InitialSuperAdminPasswordService $initialSuperAdminPassword, CreateUserAction $createUser): void
    {
        if (! app()->environment(self::ENVIRONMENTS)) {
            $this->command?->warn('Skipped the initial super-admin. Use php artisan excubia:setup-link.');

            return;
        }

        $configuredPassword = config('super_admin.password');
        $password = is_string($configuredPassword) ? $configuredPassword : null;

        $lastName = config('super_admin.last_name');
        $lastName = is_string($lastName) && $lastName !== '' ? $lastName : null;
        $reasons = $initialSuperAdminPassword->rejectionReasons($password, User::passwordOwner((string) config('super_admin.first_name'), $lastName, (string) config('super_admin.email')));

        if ($reasons !== []) {
            $this->command?->warn('Skipped the initial super-admin (INITIAL_SUPER_ADMIN_PASSWORD): '.implode('; ', $reasons));

            return;
        }

        if (User::query()->where('email', config('super_admin.email'))->exists()) {
            $this->command?->warn('Skipped the initial super-admin because the configured account already exists.');

            return;
        }

        try {
            $createUser->execute(
                null,
                (string) config('super_admin.first_name'),
                $lastName,
                (string) config('super_admin.email'),
                null,
                (string) $password,
                [RoleEnum::SuperAdmin->value],
                shouldBootstrapSuperAdmin: true,
            );
        } catch (InstanceSuperAdminAlreadyBootstrappedException) {
            $this->command?->warn('Skipped the initial super-admin because instance super-admin setup is already complete.');
        }
    }
}
