<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\FindingDismissalData;
use App\Enums\FindingDismissalKindEnum;
use App\Models\Finding;
use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Dismisses a finding of a project, or removes its dismissal (#18). Needs `can-dismiss-findings`
 * and a project the user may see; the finding must belong to the project. A dismissal needs a
 * kind and reason and may end on a day from today on (`until`, inclusive, as in excubia.json).
 */
class UpdateFindingDismissalRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        $finding = $this->route('finding');
        $user = $this->user();

        return $user !== null
            && $project instanceof Project
            && $finding instanceof Finding
            && $finding->project_id === $project->id
            && $user->can('manageFindings', $project);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'is_dismissed' => ['required', 'boolean'],
            'kind' => [Rule::requiredIf($this->boolean('is_dismissed')), 'nullable', Rule::enum(FindingDismissalKindEnum::class)],
            'reason' => ['required_if:is_dismissed,true,1', 'nullable', 'string', 'max:500'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'kind.required' => __('Choose a dismissal kind.'),
            'kind.enum' => __('Choose a dismissal kind.'),
        ];
    }

    public function dismissal(): ?FindingDismissalData
    {
        if (! $this->boolean('is_dismissed')) {
            return null;
        }

        return new FindingDismissalData(
            FindingDismissalKindEnum::from($this->string('kind')->toString()),
            $this->string('reason')->trim()->toString(),
            $this->date('until', 'Y-m-d'),
        );
    }
}
