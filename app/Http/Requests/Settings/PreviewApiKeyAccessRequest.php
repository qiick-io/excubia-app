<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\ApiKeyScopeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A session can preview only a key for the signed-in user. */
final class PreviewApiKeyAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('web') !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scopes' => ['sometimes', 'array', 'list', 'max:'.count(ApiKeyScopeEnum::cases())],
            'scopes.*' => ['required', 'string', 'distinct', Rule::enum(ApiKeyScopeEnum::class)],
        ];
    }
}
