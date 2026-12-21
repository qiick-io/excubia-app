<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesProjectAssigneeTrait;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Assigns an exception group or a finding of a project, or unassigns it (`assigned_user_id`
 * null) (#254). Assigning is part of handling the item, so it needs the same permission as its
 * other actions (`can-manage-exceptions` for an exception group, `can-dismiss-findings` for a
 * finding) and a project the user may see. The assignee must be active and able to see the
 * project too (ProjectAssigneeService), or the assignment would leak it.
 */
class UpdateAssigneeRequest extends FormRequest
{
    use ResolvesProjectAssigneeTrait;

    public function authorize(): bool
    {
        $project = $this->route('project');
        $item = $this->item();
        $user = $this->user();

        if ($user === null || ! $project instanceof Project || $item === null || $item->project_id !== $project->id) {
            return false;
        }

        return $user->can($item instanceof ExceptionGroup ? 'manageExceptions' : 'manageFindings', $project);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'assigned_user_id' => ['bail', 'present', 'nullable', 'uuid', 'exists:users,public_id'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateAssignee($validator)];
    }

    /**
     * The exception group or finding of the route.
     */
    public function item(): ExceptionGroup|Finding|null
    {
        $item = $this->route('exceptionGroup') ?? $this->route('finding');

        return $item instanceof ExceptionGroup || $item instanceof Finding ? $item : null;
    }
}
