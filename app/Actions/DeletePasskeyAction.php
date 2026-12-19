<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Removes a passkey unless it is the only way the account can sign in. The package's own
 * action deletes without looking, which would lock out an account without a password or SSO.
 */
final class DeletePasskeyAction extends DeletePasskey
{
    public function __construct(private readonly StepUpFactorsService $factors) {}

    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        if ($user instanceof User) {
            $factors = $this->factors->read(request(), $user);

            if (! $factors->hasPassword && $factors->issuer === null
                && ! $user->passkeys()->whereKeyNot($passkey->getKey())->lockForUpdate()->exists()) {
                $message = __('This passkey is the only way to sign in. Add another passkey or set a password first.');
                Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

                throw ValidationException::withMessages(['passkey' => $message]);
            }
        }

        parent::__invoke($user, $passkey);
    }
}
