<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One instance on/off setting that replaced an environment switch (the assistant, self-monitoring):
 * only `can-manage-project-settings` may change it, as every other instance setting.
 */
final class UpdateSwitchSettingRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /** @return array{isEnabled: list<string>} */
    public function rules(): array
    {
        return ['isEnabled' => ['required', 'boolean']];
    }
}
