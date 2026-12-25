<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Qiick\Oidc\Contracts\SecondFactorChallengeContract;
use Qiick\Oidc\Services\FortifySecondFactorChallengeService;
use Symfony\Component\HttpFoundation\Response;

/**
 * When an SSO login must also pass Excubia's own second factor.
 *
 * An SSO login is never weaker than a password login: the TOTP challenge runs for every user who
 * has TOTP, exactly as Fortify does after a password. The package skips it only when the signed
 * id_token proves MFA at the trusted IdP (`amr` contains `mfa`, or Signaculum's MFA `acr`;
 * `oidc.mfa` in config/oidc.php): the IdP is already the root of trust for who the user is, so
 * its signed statement of how they signed in does not lower the bar.
 *
 * A user without TOTP has no challenge to run (the package would refuse the login): they sign in,
 * and when Settings → Application requires 2FA the requirement (TwoFactorRequirementService) sends
 * them to set one up before anything else; a passkey-only user is accepted there.
 */
class OidcSecondFactorChallengeService implements SecondFactorChallengeContract
{
    public function isRequired(Model&Authenticatable $user): bool
    {
        return $user instanceof User && $user->hasEnabledTwoFactorAuthentication();
    }

    /**
     * laravel-oidc 1.0.0-rc.8 removes `$shouldRemember` from the contract. With a default, this
     * signature fits both versions. Remove the parameter with the update to rc.8.
     */
    public function challenge(Request $request, Model&Authenticatable $user, bool $shouldRemember = false): ?Response
    {
        return (new FortifySecondFactorChallengeService(isRequiredByDefault: true))->challenge($request, $user, $shouldRemember);
    }
}
