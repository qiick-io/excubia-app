<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\ExceptionInboxData;
use App\Enums\ExceptionStatusEnum;

/** Normalizes the exception inbox's shareable filters and standard page sizes. */
class ExceptionInboxQueryRequest extends ListQueryRequest
{
    /** Where a group was thrown, as excubia-core reports it in `context.kind`. */
    public const array CONTEXT_KINDS = ['request', 'job', 'command', 'unknown'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'status' => ['nullable', 'string'],
            'assigned' => ['nullable', 'string'],
            'assignee' => ['nullable', 'string', 'max:1000'],
            'new' => ['nullable', 'string'],
            'environment' => ['nullable', 'string', 'max:1000'],
            'where' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function filtersFor(int $userId): ExceptionInboxData
    {
        $status = $this->string('status')->toString();
        $assignees = explode(',', $this->string('assignee')->toString());
        $assigneeIds = [];

        foreach ($assignees as $assignee) {
            $assigneeId = filter_var($assignee, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($assigneeId !== false) {
                $assigneeIds[] = $assigneeId;
            }
        }

        return new ExceptionInboxData(
            status: $status === 'all' ? null : (ExceptionStatusEnum::tryFrom($status) ?? ExceptionStatusEnum::Open),
            search: $this->search(),
            assignedUserId: $this->query('assigned') === 'me' ? $userId : null,
            assigneeIds: array_values(array_unique($assigneeIds)),
            shouldIncludeUnassigned: in_array('none', $assignees, true),
            isNewOnly: $this->query('new') === '24h',
            isAllTime: $this->query('range') === 'all',
            environments: $this->commaList('environment'),
            contextKinds: array_values(array_intersect($this->commaList('where'), self::CONTEXT_KINDS)),
            assigneeSortDirection: $this->query('sort') === 'assignee' ? $this->sortDirection('asc') : null,
            perPage: $this->perPage(),
        );
    }

    /**
     * The distinct, non-empty values of a comma-separated filter (`environment=production,staging`).
     *
     * @return list<string>
     */
    private function commaList(string $key): array
    {
        $values = array_map(trim(...), explode(',', $this->string($key)->toString()));

        return array_values(array_unique(array_filter($values, fn (string $value): bool => $value !== '')));
    }
}
