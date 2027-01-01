<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\RevokeAccountMcpOAuthGrantsAction;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/** Fortify's forced re-enrollment replaces an existing factor and emits Enabled. */
final readonly class RevokeMcpOAuthOnTwoFactorChangeListener implements ShouldHandleEventsAfterCommit
{
    public function __construct(private RevokeAccountMcpOAuthGrantsAction $revoke) {}

    public function handle(TwoFactorAuthenticationDisabled|TwoFactorAuthenticationEnabled $event): void
    {
        $user = $event->user;
        if ($event instanceof TwoFactorAuthenticationEnabled && ($user->getPrevious()['two_factor_secret'] ?? null) === null) {
            return;
        }

        $reason = $event instanceof TwoFactorAuthenticationDisabled
            ? RevocationReasonEnum::TwoFactorDisabled : RevocationReasonEnum::TwoFactorReset;

        $request = app(Request::class);
        $authenticatedUser = $request->user();
        $actor = $authenticatedUser instanceof User ? $authenticatedUser : null;
        $isComplete = $this->revoke->execute($user, $reason, actor: $actor);
        activity('auth')->event('two_factor_changed')->performedOn($user)
            ->causedBy($actor)
            ->withProperties(['reason' => $reason->value])
            ->log('Two-factor authentication changed');

        if (! $isComplete && $request->hasSession()) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('Some connected apps could not be fully revoked. Check Connected apps for their current status.')]);
        }
    }
}
