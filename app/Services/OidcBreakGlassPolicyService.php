<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Oidc\Contracts\BreakGlassPolicyContract;

/**
 * Who still signs in locally (password or passkey) in SSO-only mode, so an unreachable or
 * misconfigured IdP never locks the owner out: an active, effective `super-admin` (not a mixed
 * holder whose bypass qiick/laravel-access withholds) with a second factor
 * (a confirmed TOTP or a passkey, the same factors TwoFactorRequirementService accepts).
 * A password alone never gets past SSO-only mode: the password path also needs a confirmed TOTP
 * (FortifyServiceProvider), so Fortify challenges it; a passkey counts for the passkey login.
 *
 * The password form of a break-glass sign-in is at `/login?local=1`. Outside SSO-only mode the
 * policy is not consulted: every active user keeps local login next to SSO.
 */
class OidcBreakGlassPolicyService implements BreakGlassPolicyContract
{
    /** The super-admin role holders one ID page of the break-glass check reads. */
    private const int HOLDER_PAGE_SIZE = 100;

    public function __construct(private EffectivePermissionResolver $resolver, private ActiveUsersService $activeUsers) {}

    public function isBreakGlassAccount(Authenticatable $user): bool
    {
        if (! $user instanceof User || ! $user->is_active || ! $this->resolver->isSuperAdmin($user)) {
            return false;
        }

        // An account created through SSO has no password: its authenticator app alone signs nobody in.
        return ($user->password !== null && $user->hasEnabledTwoFactorAuthentication()) || $user->hasPasskeysEnabled();
    }

    /** Whether somebody, other than `$except`, could still sign in locally once SSO-only mode is on. */
    public function hasBreakGlassAccount(?User $except = null): bool
    {
        // Only super-admin role holders can qualify: ID pages of those, stopping at the first one.
        return $this->activeUsers->superAdminRoleHolders()->whereKeyNot($except?->getKey() ?? [])->lazyById(self::HOLDER_PAGE_SIZE)
            ->contains(fn (User $user): bool => $this->isBreakGlassAccount($user));
    }
}
