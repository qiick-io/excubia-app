<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\CheckCategoryEnum;
use App\Enums\FindingDismissalKindEnum;
use App\Enums\SeverityEnum;

/** The filters, order and page of one authorized project's Findings tab. */
readonly class FindingInboxData
{
    /**
     * @param  'open'|'dismissed'|'resolved'|'all'  $status
     * @param  list<string>  $assignees  Public user ids and `none`; empty for everyone.
     * @param  'asc'|'desc'|null  $assigneeSortDirection
     */
    public function __construct(
        public string $status,
        public ?FindingDismissalKindEnum $dismissalKind,
        public string $search,
        public bool $isMine,
        public bool $isNewOnly,
        public array $assignees,
        public ?SeverityEnum $severity,
        public ?CheckCategoryEnum $category,
        public string $checkId,
        public ?string $assigneeSortDirection,
        public int $page,
        public int $perPage,
    ) {}

    /** @return array{status: string, dismissalKind: string|null, search: string, isMine: bool, isNewOnly: bool, assignees: list<string>, severity: string|null, category: string|null, check: string|null, direction: string|null} */
    public function filters(): array
    {
        return [
            'status' => $this->status,
            'dismissalKind' => $this->dismissalKind?->value,
            'search' => $this->search,
            'isMine' => $this->isMine,
            'isNewOnly' => $this->isNewOnly,
            'assignees' => $this->assignees,
            'severity' => $this->severity?->value,
            'category' => $this->category?->value,
            'check' => $this->checkId === '' ? null : $this->checkId,
            'direction' => $this->assigneeSortDirection,
        ];
    }
}
