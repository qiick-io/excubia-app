<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Validates the admin step of the first-run wizard (#116). Allowed only while no user exists:
 * once an admin is there, the wizard is locked (403).
 */
class StoreFirstAdminRequest extends ValidateSetupLinkRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => Str::lower($email)]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string'],
            'organisation_name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($this->string('first_name')->toString(), $this->string('last_name')->toString(), $this->string('email')->toString()))],
        ];
    }

    /** Resolve the installation default after validation has rejected non-string names. */
    public function organisationName(): string
    {
        return $this->input('organisation_name') === null
            ? app(SetupTokenService::class)->defaultOrganisationName()
            : $this->string('organisation_name')->toString();
    }
}
