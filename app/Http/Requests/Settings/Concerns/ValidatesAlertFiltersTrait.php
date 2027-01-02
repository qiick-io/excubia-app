<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings\Concerns;

use App\Data\AlertFilterData;
use App\Enums\AlertEventEnum;
use App\Enums\SeverityEnum;
use App\Models\Project;
use App\Models\ProjectGroup;
use Illuminate\Validation\Rule;

/**
 * Validation of an alert filter (#22) under a key (`channels.slack`, `alerts`): a required
 * minimum severity, the event types (none checked: no event), and the projects and project groups
 * (#252; neither picked: every project).
 */
trait ValidatesAlertFiltersTrait
{
    /**
     * @param  array<mixed>  $projectIds  the submitted project ids the filter may name, for Rule::in()
     * @return array<string, array<mixed>>
     */
    protected function alertFilterRules(string $key, array $projectIds): array
    {
        return [
            "{$key}.minimum_severity" => ['required', Rule::enum(SeverityEnum::class)],
            "{$key}.event_types" => ['nullable', 'array'],
            "{$key}.event_types.*" => ['string', 'distinct', Rule::in(AlertEventEnum::selectableValues())],
            "{$key}.project_ids" => ['nullable', 'array'],
            "{$key}.project_ids.*" => ['integer', 'distinct', Rule::in($projectIds)],
            "{$key}.project_group_ids" => ['nullable', 'array'],
            "{$key}.project_group_ids.*" => ['integer', 'distinct', Rule::exists(ProjectGroup::class, 'id')],
        ];
    }

    /**
     * The submitted project ids under the keys that the user may see: one scoped query for the
     * submitted ids only, never the whole visible inventory.
     *
     * @param  list<string>  $keys  dotted input keys of project id lists
     * @return list<int>
     */
    protected function visibleSubmittedProjectIds(array $keys): array
    {
        $submitted = [];

        foreach ($keys as $key) {
            foreach ((array) $this->input($key, []) as $id) {
                if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                    $submitted[(int) $id] = true;
                }
            }
        }

        return $submitted === [] ? [] : array_values(array_map(intval(...), Project::query()->visibleTo($this->user())
            ->whereIntegerInRaw('id', array_keys($submitted))->pluck('id')->all()));
    }

    protected function alertFilter(string $key): AlertFilterData
    {
        return new AlertFilterData(
            SeverityEnum::from($this->string("{$key}.minimum_severity")->toString()),
            array_values(array_map('strval', (array) $this->input("{$key}.event_types", []))),
            array_values(array_map('intval', (array) $this->input("{$key}.project_ids", []))),
            array_values(array_map('intval', (array) $this->input("{$key}.project_group_ids", []))),
        );
    }
}
