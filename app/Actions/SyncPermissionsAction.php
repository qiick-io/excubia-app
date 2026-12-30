<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates every PermissionEnum permission and resets the built-in roles to their default
 * mapping. Run by PermissionSeeder on deploy and by the "Sync" button on the permissions page.
 *
 * Idempotent: built-in roles are read-only in the UI, so resetting them loses nothing;
 * custom roles are left untouched. Stale permissions are not pruned.
 */
class SyncPermissionsAction
{
    public function __construct(private readonly ProvisionOrganisationAccessAction $access) {}

    public function execute(): void
    {
        DB::transaction($this->sync(...));
    }

    private function sync(): void
    {
        // The admin grant below takes the access mutex, and a confirmed browser write takes it
        // before the role rows: take it first here too, so both wait in the same order.
        AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionEnum::cases() as $permission) {
            Permission::findOrCreate($permission->value);
        }

        // A role assignment being confirmed holds these rows: wait for it, or make it wait for this
        // reset. All of them at once and by ID, the order an assignment locks them in.
        Role::query()->where('guard_name', 'web')->whereIn('name', array_column(RoleEnum::cases(), 'value'))
            ->orderBy('id')->lockForUpdate()->get();

        foreach (RoleEnum::cases() as $roleEnum) {
            $role = Role::query()->firstOrCreate([
                'name' => $roleEnum->value,
                'guard_name' => 'web',
                'organisation_id' => $roleEnum === RoleEnum::SuperAdmin ? null : getPermissionsTeamId(),
            ]);
            $role->syncPermissions(
                array_map(fn (PermissionEnum $permission): string => $permission->value, $roleEnum->defaultPermissions()),
            );

            if ($roleEnum === RoleEnum::Admin) {
                $this->access->grantAdminRole((string) getPermissionsTeamId(), $role);
            }
        }
    }
}
