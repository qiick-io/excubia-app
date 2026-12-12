<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/** Validates the independent CIMD switch on the integrations screen. */
final class UpdateMcpCimdSettingRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /** @return array{isEnabled: list<string>} */
    public function rules(): array
    {
        return ['isEnabled' => ['required', 'boolean']];
    }
}
