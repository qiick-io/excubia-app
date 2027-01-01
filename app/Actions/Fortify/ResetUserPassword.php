<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\RevokeRecoveredAccountCredentialsAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly RevokeRecoveredAccountCredentialsAction $revokeCredentials) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules($user),
        ])->validate();

        // A reset by email link is account recovery: the person signs in again everywhere.
        DB::transaction(function () use ($user, $input): void {
            $user->forceFill([
                'password' => $input['password'],
            ])->save();
            $this->revokeCredentials->revokeKeysAndSessions($user, actor: $user);
        });
        $this->revokeCredentials->revokeOAuthGrants($user, actor: $user);
    }
}
