<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * The one password gate for the initial super admin, shared by `db:seed` and `excubia:create-user`.
 *
 * A known credential must never bootstrap an install, locally included: the password has to be
 * set, differ from `password` regardless of case and satisfy the configured Password::defaults(),
 * which CreateUserAction enforces again when it hashes the password.
 * The reasons are plain messages so both surfaces report exactly why a password was refused.
 */
class InitialSuperAdminPasswordService
{
    /**
     * @param  array<string, mixed>  $owner  the account's attributes (User::passwordOwner()), for context-specific words
     * @return list<string> why the password is refused; empty when it is allowed
     */
    public function rejectionReasons(#[\SensitiveParameter] ?string $password, array $owner = []): array
    {
        if ($password === null || $password === '') {
            return ['The password is not set'];
        }

        $reasons = [];

        if (strcasecmp($password, 'password') === 0) {
            $reasons[] = 'The password must not be the known default "password"';
        }

        $validator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', app(PasswordPolicyService::class)->forAccount($owner)]],
        );

        if ($validator->fails()) {
            $reasons[] = 'The password does not meet the password policy: '.implode(' ', $validator->errors()->all());
        }

        return $reasons;
    }
}
