<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Project;
use App\Models\ProjectGroup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Validates a project group with its projects, for both create and update (route `project_group`
 * on update). Only projects the actor can see may be added, so a group never reveals a project.
 */
class ProjectGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        $projectGroup = $this->route('project_group');

        return $projectGroup instanceof ProjectGroup
            ? (bool) $this->user()?->can('update', $projectGroup)
            : (bool) $this->user()?->can('create', ProjectGroup::class);
    }

    /** Resolve UUIDs before checking the existing visible-project selection. */
    protected function prepareForValidation(): void
    {
        $projects = $this->input('projects');

        if (! is_array($projects)) {
            return;
        }

        $publicIds = array_map(strtolower(...), array_filter($projects, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

        if ($publicIds !== []) {
            $ids = Project::query()->whereIn('public_id', $publicIds)->pluck('id', 'public_id');
            $this->merge(['projects' => array_map(
                static fn (mixed $id): mixed => is_string($id) ? ($ids[strtolower($id)] ?? $id) : $id,
                $projects,
            )]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $projectGroup = $this->route('project_group');

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique(ProjectGroup::class)->where('organisation_id', getPermissionsTeamId())
                ->ignore($projectGroup instanceof ProjectGroup ? $projectGroup->id : null)],
            'description' => ['nullable', 'string', 'max:1000'],
            'projects' => ['array'],
            // One scoped query for the submitted ids only, never the whole visible inventory.
            'projects.*' => ['integer', 'distinct', Rule::in($this->projectIds() === [] ? [] : Project::query()->visibleTo($this->user())
                ->whereIntegerInRaw('id', $this->projectIds())->pluck('id')->all())],
        ];
    }

    /**
     * @return list<int>
     */
    public function projectIds(): array
    {
        return array_values(array_map(intval(...), array_filter($this->array('projects'), is_numeric(...))));
    }
}
