<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\ConsumeSavedRecoveryCodeAction;
use App\Models\User;
use App\Services\StepUp\StepUpFactorsService;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;

/** Preserves the Fortify sign-in responder while sharing atomic factor claims with step-up. */
final class TwoFactorSignInController extends TwoFactorAuthenticatedSessionController
{
    public function store(TwoFactorLoginRequest $request): mixed
    {
        $user = $request->challengedUser();
        abort_unless($user instanceof User, 403);
        $stepUp = app(StepUpService::class);
        $recoveryCode = $request->input('recovery_code');
        $code = $request->input('code');
        $recovered = is_string($recoveryCode) && app(ConsumeSavedRecoveryCodeAction::class)->execute($user, $recoveryCode);

        if (! $recovered && (! is_string($code) || ! $stepUp->verifySignInTotp($request, $user, $code))) {
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        $stepUp->resetAuthenticator((string) $user->id, $recovered ? StepUpMethodEnum::RecoveryCode : StepUpMethodEnum::Totp);
        $request->session()->forget('login.id');
        event(new ValidTwoFactorAuthenticationCodeProvided($user));
        $this->guard->login($user, $request->remember());
        $request->session()->regenerate();
        $request->session()->put(StepUpFactorsService::RECOVERED_SIGN_IN, $recovered);

        return app(TwoFactorLoginResponse::class);
    }
}
