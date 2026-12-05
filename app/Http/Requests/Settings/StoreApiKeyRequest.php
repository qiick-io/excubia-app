<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Actions\RotateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use App\Rules\IpAllowlistEntryRule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings → API keys: a new personal key (#315, #351) with a name, at least one scope and an
 * required expiry, with optional IP allowlist and per-key rate limit. Session (`web`) only; scopes are enum
 * values the creator may grant (`scopesCreatorMayGrant`), normalised so write implies read.
 *
 * Expiry is the exact instant the client sent (ISO 8601 with offset), stored as UTC; there is
 * no separate update form for restrictions today, so this request is the only write path that
 * validates them (rotate re-checks scopes in {@see RotateApiKeyAction}).
 */
class StoreApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web') !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $creator = $this->user('web');
        $allowed = $creator instanceof User
            ? array_map(
                fn (ApiKeyScopeEnum $scope): string => $scope->value,
                ApiKeyScopeEnum::scopesCreatorMayGrant($creator),
            )
            : [];
        $latestExpiry = now()->addDays(config()->integer('api-keys.max_lifetime_days'));

        return [
            'name' => ['required', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'distinct', Rule::in($allowed)],
            'expires_at' => ['required', Rule::date()->after('now')->beforeOrEqual($latestExpiry->toIso8601String())],
            'ip_allowlist' => ['nullable', 'array'],
            'ip_allowlist.*' => ['string', 'max:64', new IpAllowlistEntryRule],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    public function apiKeyData(): ApiKeyData
    {
        $ipAllowlist = $this->input('ip_allowlist');

        return new ApiKeyData(
            name: $this->string('name')->trim()->toString(),
            scopes: ApiKeyScopeEnum::normalize(array_values(array_map(
                fn (mixed $scope): ApiKeyScopeEnum => ApiKeyScopeEnum::from((string) $scope),
                (array) $this->input('scopes', []),
            ))),
            expiresAt: CarbonImmutable::parse($this->string('expires_at')->toString())->utc(),
            ipAllowlist: is_array($ipAllowlist) ? array_values(array_filter(array_map('strval', $ipAllowlist))) : null,
            rateLimitPerMinute: $this->filled('rate_limit_per_minute') ? $this->integer('rate_limit_per_minute') : null,
        );
    }
}
