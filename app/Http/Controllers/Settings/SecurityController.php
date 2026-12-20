<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Services\BrowserSessionTerminationOfferService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Features;

/** Shows local authentication factors and handles password changes from security settings. */
class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request, #[CurrentUser] User $user, BrowserSessionTerminationOfferService $terminationOffer): Response
    {
        $props = [
            'sessionTerminationOfferKey' => $terminationOffer->visibleOfferKey($request),
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $user
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at?->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $this->clearAbandonedEnrollment($request, $user);

            $props['twoFactorEnabled'] = $user->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Fortify's own cleanup (`ensureStateIsValid()`) disables two-factor authentication whenever
     * any of its columns is set. On an account with a passkey and no authenticator app that
     * replaced the saved recovery codes and revoked connected apps each time the page was read.
     * This keeps Fortify's timing and clears only an unconfirmed secret.
     */
    private function clearAbandonedEnrollment(TwoFactorAuthenticationRequest $request, User $user): void
    {
        $session = $request->session();
        $now = now()->getTimestamp();
        $isPending = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            $session->put('two_factor_empty_at', $now);
        }

        if (! $isPending) {
            $session->forget('two_factor_confirming_at');

            return;
        }

        // The first read with a pending secret starts the clock, as in Fortify: a later one ends it.
        if ($session->get('two_factor_confirming_at') === null) {
            $session->put('two_factor_confirming_at', $now);
        }

        if (! $session->hasOldInput('code') && $session->get('two_factor_confirming_at', 0) !== $now) {
            // Only the enrollment this request saw, and only while it is unconfirmed: a confirmation
            // that takes the row first keeps its secret. Enabling replaced the recovery codes: a
            // passkey still needs them, an account without one does not.
            DB::transaction(function () use ($user): void {
                // A passkey registration takes this row lock before it decides to keep the codes, and
                // the codes are cleared in the same write that finds no passkey.
                User::query()->whereKey($user->id)->lockForUpdate()->value('id');
                $pending = User::query()->whereKey($user->id)->whereNull('two_factor_confirmed_at')->where('two_factor_secret', $user->two_factor_secret);
                (clone $pending)->whereDoesntHave('passkeys')->update(['two_factor_recovery_codes' => null]);
                $pending->update(['two_factor_secret' => null]);
            });
            $user->refresh();
            $session->forget('two_factor_confirming_at');
        }
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        $user->update([
            'password' => $request->password,
        ]);
        event(new PasswordUpdatedViaController($user));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }
}
