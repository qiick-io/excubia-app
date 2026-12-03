<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\ResourceAccessGovernanceService;
use App\Services\SetupTokenService;
use Illuminate\Support\Facades\Cache;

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
    ) {}

    /**
     * @return User|null The new super-admin, or null when a user already exists or the one-time
     *                   setup token is not (or no longer) valid: setup is locked.
     */
    public function execute(string $firstName, ?string $lastName, string $email, string $password, string $setupToken): ?User
    {
        return Cache::lock(SetupTokenService::LOCK, 10)->block(5, function () use ($firstName, $lastName, $email, $password, $setupToken): ?User {
            // Checked again under the lock: a token replaced or expired after the request was
            // authorized creates nobody.
            if (User::query()->exists() || ! $this->setupTokens->isValid($setupToken)) {
                return null;
            }

            $this->accessGovernance->withSetupPermissionSync($this->syncPermissions->execute(...));
            $user = $this->createUser->execute(null, $firstName, $lastName, $email, null, $password, [RoleEnum::SuperAdmin->value]);
            // The setup link works once.
            $this->setupTokens->consume();

            return $user;
        });
    }
}
