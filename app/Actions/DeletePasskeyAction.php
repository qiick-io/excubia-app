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
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Removes a passkey unless the account could not sign in afterwards. The package's own action
 * deletes without looking, which would lock out an account without a password or SSO, or a
 * break-glass administrator in SSO-only mode whose password needs a second factor.
 */
final class DeletePasskeyAction extends DeletePasskey
{
    public function __construct(
        private readonly StepUpFactorsService $factors,
        private readonly RevokeAccountMcpOAuthGrantsAction $revokeOAuth,
    ) {}

    public function __invoke(Authenticatable $user, Passkey $passkey): void
    {
        if ($user instanceof User && ! $this->factors->canSignInWithout($user, $passkey)) {
            $message = __('This passkey is the only way to sign in. Add another passkey or set a password first.');
            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            throw ValidationException::withMessages(['passkey' => $message]);
        }

        if ($user instanceof User && $this->factors->isLastBreakGlassFactor($user, $passkey)) {
            $message = __('SSO-only mode needs an active super-admin who can still sign in locally: with a password and two-factor authentication, or with a passkey.');
            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            throw ValidationException::withMessages(['passkey' => $message]);
        }

        parent::__invoke($user, $passkey);

        if ($user instanceof User) {
            $user->getConnection()->afterCommit(function () use ($user): void {
                if (! $this->revokeOAuth->execute($user, RevocationReasonEnum::TwoFactorDisabled, actor: $user)) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => __('Some connected apps could not be fully revoked. Check Connected apps for their current status.')]);
                }
            });
        }
    }
}
