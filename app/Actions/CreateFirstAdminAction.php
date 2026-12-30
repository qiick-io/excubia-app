<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\ResourceAccessGovernanceService;
use App\Services\SetupTokenService;
use App\Services\SuperAdminGuardService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;

/**
 * Creates the first super-admin from the first-run wizard (#116). It only works while the
 * database has no user: the check runs under a lock, so two concurrent wizard submits cannot
 * both create an admin. The built-in roles are synced first, as `excubia:create-user` does,
 * because a fresh install may never have run `db:seed`.
 */
class CreateFirstAdminAction
{
    public function __construct(
        private SyncPermissionsAction $syncPermissions,
        private CreateUserAction $createUser,
        private SetupTokenService $setupTokens,
        private ResourceAccessGovernanceService $accessGovernance,
        private RenameInstallationOrganisationAction $renameOrganisation,
    ) {}

    /**
     * @return User|null The new super-admin, or null when a user already exists or the one-time
     *                   setup token is not (or no longer) valid: setup is locked.
     */
    public function execute(string $firstName, ?string $lastName, string $email, string $password, string $setupToken, string $organisationName): ?User
    {
        return Cache::lock(SetupTokenService::LOCK, 10)->block(5, function () use ($firstName, $lastName, $email, $password, $setupToken, $organisationName): ?User {
            // Checked again under the lock: a token replaced or expired after the request was
            // authorized creates nobody.
            if (User::query()->useWritePdo()->exists() || ! $this->setupTokens->isValid($setupToken)) {
                return null;
            }

            $this->accessGovernance->withSetupPermissionSync($this->syncPermissions->execute(...));
            $connection = DB::connection();
            AccessAuthorityLockService::assertCommittedIsolation($connection);
            $user = $connection->transaction(function () use ($connection, $firstName, $lastName, $email, $password, $organisationName): ?User {
                AccessAuthorityLockService::acquire($connection, shouldAdvance: false);

                if (User::query()->useWritePdo()->exists()) {
                    return null;
                }

                $this->renameOrganisation->execute($organisationName);

                return $this->createUser->execute(null, $firstName, $lastName, $email, null, $password, [RoleEnum::SuperAdmin->value], shouldBootstrapSuperAdmin: true);
            }, SuperAdminGuardService::TRANSACTION_ATTEMPTS);

            if ($user !== null) {
                $this->setupTokens->consume();
            }

            return $user;
        });
    }
}
