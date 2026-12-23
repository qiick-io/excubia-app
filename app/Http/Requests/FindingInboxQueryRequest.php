<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\FindingInboxData;
use App\Enums\CheckCategoryEnum;
use App\Enums\FindingDismissalKindEnum;
use App\Enums\SeverityEnum;
use Illuminate\Support\Str;

/** Normalizes the Findings tab's shareable filters and standard page sizes. */
class FindingInboxQueryRequest extends ListQueryRequest
{
    private const array STATUSES = ['open', 'dismissed', 'resolved', 'all'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'status' => ['nullable', 'string'],
            'dismissal_kind' => ['nullable', 'string'],
            'assigned' => ['nullable', 'string'],
            'assignee' => ['nullable', 'string', 'max:1000'],
            'new' => ['nullable', 'string'],
            'severity' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'check' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function inbox(): FindingInboxData
    {
        $status = $this->string('status')->toString();
        $dismissalKind = FindingDismissalKindEnum::tryFrom($this->string('dismissal_kind')->toString());
        $assignees = array_map(strtolower(...), explode(',', $this->string('assignee')->toString()));

        return new FindingInboxData(
            // A link with only a dismissal kind means the dismissed findings it applies to.
            status: in_array($status, self::STATUSES, true) ? $status : ($dismissalKind === null ? 'open' : 'dismissed'),
            dismissalKind: $dismissalKind,
            search: $this->search(),
            isMine: $this->query('assigned') === 'me',
            isNewOnly: $this->query('new') === '24h',
            assignees: array_values(array_unique(array_filter($assignees, fn (string $id): bool => $id === 'none' || Str::isUuid($id)))),
            severity: SeverityEnum::tryFrom($this->string('severity')->toString()),
            category: CheckCategoryEnum::tryFrom($this->string('category')->toString()),
            checkId: $this->string('check')->toString(),
            assigneeSortDirection: $this->query('sort') === 'assignee' ? $this->sortDirection('asc') : null,
            page: max(1, $this->integer('page')),
            perPage: $this->perPage(),
        );
    }
}
