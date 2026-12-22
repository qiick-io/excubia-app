<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use App\Services\ActivityRetentionService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Qiick\Audit\Audit;

/**
 * Validates the General settings page: application name, bug report link, Checks, Data
 * retention and Activity log retention.
 *
 * Canonical install name key is `app_name` (fleet shared shape). Clients that still
 * send Externa's `name` are accepted: it is copied onto `app_name` when `app_name`
 * is absent, and never drops a value that already lives under `app_name`.
 */
class UpdateProjectSettingsRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /** URL keys of the Reporting section. */
    private const URL_KEYS = ['url', 'report_issue_url', 'report_bug_url', 'report_error_url'];

    /** Number keys with their bounds: Checks and Data retention. */
    private const NUMBER_KEYS = [
        'stale_after_hours' => [1, 8760],
        'pennant_stale_after_days' => [1, 3650],
        'reports_kept_per_project' => [1, 1000],
        'runtime_retention_days' => [1, 3650],
        'exceptions_retention_days' => [1, 3650],
    ];

    /**
     * Map legacy `name` onto `app_name` before validation (API / MCP compatibility).
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('app_name') || ! $this->exists('name')) {
            return;
        }

        $this->merge([
            'app_name' => $this->input('name'),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'organisation_name' => ['sometimes', 'required', 'string', 'max:255'],
            'app_name' => ['nullable', 'string', 'max:100'],
            // Accepted alias of app_name; ignored once prepareForValidation has copied it.
            'name' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
        foreach (self::URL_KEYS as $key) {
            $rules[$key] = ['nullable', 'url:http,https', 'max:2048'];
        }

        // qiick/laravel-audit's bounds; it adds the longer floor of the security logs itself.
        $rules['activity_keep_latest'] = ['required', 'integer', 'min:0'];
        $rules['activity_retention_days'] = ['required', 'integer', 'between:'.Audit::retentionPolicy()->minimumAgeDays.','.ActivityRetentionService::MAXIMUM_AGE_DAYS];
        $rules['activity_max_rows'] = ['nullable', 'integer', 'min:1'];

        foreach (self::NUMBER_KEYS as $key => [$min, $max]) {
            $rules[$key] = ['required', 'integer', "between:{$min},{$max}"];
        }

        return $rules;
    }

    /**
     * Values to store, with their final types: empty text becomes null.
     *
     * @return array<string, string|int|null>
     */
    public function settings(): array
    {
        $values = [];

        foreach (['app_name', 'description', ...self::URL_KEYS] as $key) {
            $values[$key] = $this->string($key)->trim()->toString() ?: null;
        }

        $values['activity_max_rows'] = $this->filled('activity_max_rows') ? $this->integer('activity_max_rows') : null;

        foreach ([...array_keys(self::NUMBER_KEYS), 'activity_keep_latest', 'activity_retention_days'] as $key) {
            $values[$key] = $this->integer($key);
        }

        return $values;
    }
}
