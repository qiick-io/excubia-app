<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesProjectLogoTrait;
use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Validates a new project. The slug is derived from the name and must be unique too, so
 * "Shop" and "shop" cannot both exist. An optional logo comes with it (#287).
 */
class StoreProjectRequest extends FormRequest
{
    use ValidatesProjectLogoTrait;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', Project::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique(Project::class)->where('organisation_id', getPermissionsTeamId())],
            'slug' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique(Project::class)->where('organisation_id', getPermissionsTeamId()),
            ],
            'is_enabled' => ['boolean'],
            ...$this->projectLogoRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.required' => __('The name must contain letters or digits.'),
            'slug.regex' => __('The slug may only contain lowercase letters, numbers, and hyphens.'),
            'slug.unique' => __('A project with a similar name already exists.'),
        ];
    }

    /**
     * Derive the slug from the name only when the client omitted it (the drawer
     * has no slug field). An explicitly supplied slug is validated as given.
     */
    protected function prepareForValidation(): void
    {
        if ($this->exists('slug')) {
            return;
        }

        $this->merge(['slug' => Str::slug($this->string('name')->toString())]);
    }
}
