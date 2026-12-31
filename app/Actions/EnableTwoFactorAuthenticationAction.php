<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

/**
 * Fortify's forced enable overwrites a confirmed secret in place, so the authenticator app in use
 * stops working before its replacement is verified. A confirmed factor stays as it is here: the new
 * secret is only handed to the identity confirmation, which keeps it pending in this browser.
 */
final class EnableTwoFactorAuthenticationAction extends EnableTwoFactorAuthentication
{
    /** Request attribute holding the encrypted replacement secret of this request. */
    public const string REPLACEMENT_SECRET = 'two_factor.replacement_secret';

    /**
     * @param  mixed  $user
     * @param  bool  $force
     */
    public function __invoke($user, $force = false): void
    {
        if (! $user instanceof User || ! $user->hasEnabledTwoFactorAuthentication()) {
            parent::__invoke($user, $force);

            return;
        }

        if ($force === true) {
            request()->attributes->set(self::REPLACEMENT_SECRET, Fortify::currentEncrypter()->encrypt($this->provider->generateSecretKey()));
        }
    }
}
