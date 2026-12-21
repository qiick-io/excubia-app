<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAssigneeService;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/** Resolves a public user identifier for single and bulk project assignments. */
trait ResolvesProjectAssigneeTrait
{
    /** Preserve uppercase UUID inputs on databases with case-sensitive text columns. */
    protected function prepareForValidation(): void
    {
        $assigneeId = $this->input('assigned_user_id');

        if (is_string($assigneeId)) {
            $this->merge(['assigned_user_id' => strtolower($assigneeId)]);
        }
    }

    protected function validateAssignee(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->input('assigned_user_id') === null) {
            return;
        }

        $assignee = $this->assignee();
        $project = $this->route('project');

        if ($assignee === null || ! $project instanceof Project || ! app(ProjectAssigneeService::class)->canBeAssigned($assignee, $project)) {
            $validator->errors()->add('assigned_user_id', __('This user cannot see the project.'));
        }
    }

    public function assignee(): ?User
    {
        $assigneeId = $this->input('assigned_user_id');

        return is_string($assigneeId) && Str::isUuid($assigneeId)
            ? User::query()->where('public_id', $assigneeId)->first()
            : null;
    }
}
