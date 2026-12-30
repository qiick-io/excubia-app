<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;

/**
 * Confirms an authenticator app against the stored secret. Fortify verifies and saves the
 * instance the request loaded, so an enrollment cleared or replaced meanwhile would end up
 * confirmed without its secret: the row is locked and reloaded first.
 */
final class ConfirmTwoFactorAuthenticationAction extends ConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     */
    public function __invoke($user, $code): void
    {
        DB::transaction(function () use ($user, $code): void {
            if ($user instanceof User) {
                User::query()->whereKey($user->id)->lockForUpdate()->first();
                $user->refresh();
            }

            parent::__invoke($user, $code);

            if ($user instanceof User) {
                $userId = (string) $user->id;
                // Step-up takes its state lock before the user row lock.
                DB::afterCommit(static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Totp));
            }
        });
    }
}
