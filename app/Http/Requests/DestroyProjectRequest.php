<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Permanent project delete: the typed name must match literally before the row goes.
 *
 * `confirmation` is excluded from TrimStrings so surrounding whitespace is significant.
 */
class DestroyProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project
            && (bool) $this->user()?->can('delete', $project);
    }

    /** The step-up dialog supplies the name. Existing callers may still send it in the form. */
    protected function prepareForValidation(): void
    {
        if (! $this->has('confirmation')) {
            $this->merge(['confirmation' => $this->input('typed_name')]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('confirmation')) {
                return;
            }

            $project = $this->route('project');

            if (! $project instanceof Project) {
                return;
            }

            $confirmation = $this->input('confirmation');

            if (! is_string($confirmation) || $confirmation !== $project->name) {
                $validator->errors()->add(
                    'confirmation',
                    __('The typed name does not match.'),
                );
            }
        });
    }
}
