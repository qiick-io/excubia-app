<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Password;

/**
 * Laravel's reset-link mail, queued (#472): sent in the request, it made the answer for an
 * existing address measurably slower than for an unknown one, which tells them apart.
 */
class ResetPasswordNotification extends ResetPassword implements ShouldQueue
{
    use Queueable;

    /** A queued notification may be delivered after the account's mailbox has changed. */
    public function shouldSend(User $user): bool
    {
        return $user->hasVerifiedEmail() && Password::broker(config()->string('fortify.passwords'))->tokenExists($user, $this->token);
    }
}
