<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use App\Services\SettingsRepositoryService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates the Authentication & security page (password policy, login attempts, required 2FA,
 * SSO). An empty client secret keeps the stored one.
 *
 * Canonical password shape is the shared `password_policy` enum (`weak` / `medium` /
 * `strong`). Signaculum-style discrete flags are accepted as a write alias and mapped onto
 * that enum when `password_policy` is absent (API / MCP compatibility); they are never stored.
 */
class UpdateProjectSecuritySettingsRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /**
     * Map discrete password rule flags onto `password_policy` when the enum is omitted.
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('password_policy') || ! $this->hasDiscretePasswordFlags()) {
            return;
        }

        $this->merge([
            'password_policy' => $this->passwordPolicyFromDiscreteFlags(),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'password_policy' => ['required', Rule::in(SettingsRepositoryService::PASSWORD_POLICIES)],
            // Write-only aliases of password_policy (Signaculum discrete shape); not stored.
            'password_min_length' => ['sometimes', 'integer', 'between:8,128'],
            'password_require_mixed_case' => ['sometimes', 'boolean'],
            'password_require_numbers' => ['sometimes', 'boolean'],
            'password_require_symbols' => ['sometimes', 'boolean'],
            'password_reject_compromised' => ['sometimes', 'boolean'],
            'login_max_attempts' => ['required', 'integer', 'between:1,100'],
            'two_factor_required' => ['required', 'boolean'],
            'oidc_enabled' => ['boolean'],
            'oidc_issuer' => ['nullable', 'required_if_accepted:oidc_enabled', 'url:http,https', 'max:2048'],
            'oidc_client_id' => ['nullable', 'required_if_accepted:oidc_enabled', 'string', 'max:255'],
            'oidc_client_secret' => ['nullable', 'string', 'max:2048'],
            'oidc_button_label' => ['nullable', 'string', 'max:100'],
            'oidc_jit_provisioning' => ['boolean'],
            'oidc_auto_link' => ['boolean'],
            'oidc_only' => ['boolean'],
        ];
    }

    private function hasDiscretePasswordFlags(): bool
    {
        return $this->exists('password_min_length')
            || $this->exists('password_require_mixed_case')
            || $this->exists('password_require_numbers')
            || $this->exists('password_require_symbols')
            || $this->exists('password_reject_compromised');
    }

    /**
     * Map Signaculum discrete flags onto the fleet enum: compromised or length ≥ 15 → strong;
     * length ≥ 12 or any character-class flag → medium; otherwise weak.
     */
    private function passwordPolicyFromDiscreteFlags(): string
    {
        $minimumLength = (int) $this->input('password_min_length', SettingsRepositoryService::MINIMUM_PASSWORD_LENGTH);
        $requiresCharacterClass = $this->boolean('password_require_mixed_case')
            || $this->boolean('password_require_numbers')
            || $this->boolean('password_require_symbols');

        if ($this->boolean('password_reject_compromised') || $minimumLength >= 15) {
            return 'strong';
        }

        if ($minimumLength >= 12 || $requiresCharacterClass) {
            return 'medium';
        }

        return 'weak';
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->boolean('oidc_enabled')
                && ! $this->filled('oidc_client_secret')
                && app(SettingsRepositoryService::class)->oidcClientSecret() === null) {
                $validator->errors()->add('oidc_client_secret', __('The client secret is required to enable SSO.'));
            }
        }];
    }

    /**
     * Values to store, with their final types.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return [
            'password_policy' => $this->string('password_policy')->toString(),
            'login_max_attempts' => $this->integer('login_max_attempts'),
            'two_factor_required' => $this->boolean('two_factor_required'),
            'oidc_enabled' => $this->boolean('oidc_enabled'),
            'oidc_issuer' => $this->string('oidc_issuer')->trim()->toString() ?: null,
            'oidc_client_id' => $this->string('oidc_client_id')->trim()->toString() ?: null,
            'oidc_client_secret' => $this->string('oidc_client_secret')->toString() ?: null,
            'oidc_button_label' => $this->string('oidc_button_label')->trim()->toString() ?: null,
            'oidc_jit_provisioning' => $this->boolean('oidc_jit_provisioning'),
            'oidc_auto_link' => $this->boolean('oidc_auto_link'),
            'oidc_only' => $this->boolean('oidc_only'),
        ];
    }
}
