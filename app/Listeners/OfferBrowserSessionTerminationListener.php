<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\ConfirmTwoFactorAuthenticationAction;
use App\Models\User;
use App\Services\BrowserSessionTerminationOfferService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/** Offers to end other sign-ins only after the framework or security settings saved a factor change. */
class OfferBrowserSessionTerminationListener
{
    public function __construct(private readonly BrowserSessionTerminationOfferService $terminationOffer) {}

    public function handle(
        PasswordReset|PasswordUpdatedViaController|PasskeyRegistered|PasskeyDeleted|TwoFactorAuthenticationConfirmed|TwoFactorAuthenticationDisabled|TwoFactorAuthenticationEnabled|RecoveryCodesGenerated $event,
    ): void {
        $request = app(Request::class);

        if ($event instanceof TwoFactorAuthenticationEnabled && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm')) {
            return;
        }

        // A replaced authenticator app has already signed out the other browsers.
        if ($request->attributes->get(ConfirmTwoFactorAuthenticationAction::REPLACED) === true) {
            return;
        }

        if ($event->user instanceof User && $request->hasSession()) {
            $this->terminationOffer->offer($request, $event->user);
        }
    }
}
