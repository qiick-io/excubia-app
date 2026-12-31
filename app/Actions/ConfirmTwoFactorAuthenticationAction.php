<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\BrowserSession;
use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Confirms an authenticator app against the stored secret, or a replacement against the secret
 * pending in this browser. Fortify verifies and saves the instance the request loaded, so an
 * enrollment cleared or replaced meanwhile would end up confirmed without its secret: the row is
 * locked and reloaded first.
 */
final class ConfirmTwoFactorAuthenticationAction extends ConfirmTwoFactorAuthentication
{
    /** Request attribute set while a verified replacement is saved. */
    public const string REPLACED = 'two_factor.replaced';

    /**
     * @param  mixed  $user
     * @param  int|string  $code
     */
    public function __invoke($user, #[\SensitiveParameter] $code): void
    {
        // Fortify takes a JSON number as well as the form's string.
        $code = is_int($code) ? (string) $code : $code;

        DB::transaction(function () use ($user, $code): void {
            if ($user instanceof User) {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $user->refresh();
            }

            if ($user instanceof User && $user->hasEnabledTwoFactorAuthentication()) {
                $this->confirmReplacement($user, $code);
            } else {
                parent::__invoke($user, $code);
            }

            if ($user instanceof User) {
                $this->claimCode($user, $code);
                $userId = (string) $user->id;
                // Step-up takes its state lock before the user row lock.
                DB::afterCommit(static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Totp));
            }
        });
    }

    /** The old secret signs in until this point: only a verified replacement takes its place. */
    private function confirmReplacement(User $user, #[\SensitiveParameter] mixed $code): void
    {
        $request = request();
        $actions = app(StepUpActionService::class);
        $secret = $actions->replacementSecret($request, $user);
        if ($secret === null) {
            throw ValidationException::withMessages(['code' => [__('Start replacing the authenticator app again.')]])
                ->errorBag('confirmTwoFactorAuthentication');
        }

        $request->attributes->set(self::REPLACED, true);
        // Fortify verifies the code against the pending secret before it saves anything.
        $candidate = (clone $user)->forceFill(['two_factor_secret' => $secret]);
        parent::__invoke($candidate, $code);
        $user->setRawAttributes($candidate->getAttributes(), sync: true);

        $browserSession = $request->session()->get(BrowserSession::SESSION_KEY);
        $revokedCount = app(RevokeBrowserSessionsAction::class)->execute($user->id, exceptPublicId: is_string($browserSession) ? $browserSession : null);
        activity('auth')->event(ActivityEventEnum::TwoFactorReplaced->value)->performedOn($user)->causedBy($user)
            ->withProperties(['revoked_count' => $revokedCount])
            ->log('Authenticator app replaced');

        DB::afterCommit(static function () use ($request, $actions, $user): void {
            $actions->forgetEnrollment($request);
            if (! app(RevokeAccountMcpOAuthGrantsAction::class)->execute($user, RevocationReasonEnum::TwoFactorReset)) {
                Inertia::flash('toast', ['type' => 'warning', 'message' => __('Some connected apps could not be fully revoked. Check Connected apps for their current status.')]);
            }
        });
    }

    /**
     * Fortify's check keeps its own replay record. Claim the code in the step-up state too, so it
     * cannot sign in or confirm an action a second time.
     */
    private function claimCode(User $user, #[\SensitiveParameter] mixed $code): void
    {
        $request = request();
        $claim = static function () use ($request, $user, $code): void {
            if (! is_string($code) || ! app(StepUpService::class)->verifySignInTotp($request, $user, $code)) {
                throw ValidationException::withMessages(['code' => [__('The provided two factor authentication code was invalid.')]])
                    ->errorBag('confirmTwoFactorAuthentication');
            }
        };

        // Inside a confirmed action the package saves the step-up state after the action returns.
        if ($request->attributes->has(RequireIdentityConfirmationMiddleware::APPROVED_ACTION)) {
            $request->attributes->set(RequireIdentityConfirmationMiddleware::AFTER_PROOF, [
                ...(array) $request->attributes->get(RequireIdentityConfirmationMiddleware::AFTER_PROOF, []),
                $claim,
            ]);
        } else {
            $claim();
        }
    }
}
