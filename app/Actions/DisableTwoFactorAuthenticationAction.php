<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Keeps the authenticator app of a person who could not sign in without it: in SSO-only mode
 * a break-glass password is refused unless a confirmed authenticator app goes with it.
 */
final class DisableTwoFactorAuthenticationAction extends DisableTwoFactorAuthentication
{
    public function __construct(private readonly StepUpFactorsService $factors) {}

    /** @param mixed $user */
    public function __invoke($user): void
    {
        // Only the person's own request is checked: an administrator's reset must stay possible.
        if ($user instanceof User && request()->routeIs('two-factor.disable')
            && $user->hasEnabledTwoFactorAuthentication() && ! $this->factors->canSignInWithout($user, isAuthenticatorRemoved: true)) {
            $message = __('The authenticator app is the only way to sign in. Add a passkey first.');
            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            throw ValidationException::withMessages(['two_factor' => $message]);
        }

        parent::__invoke($user);
    }
}
