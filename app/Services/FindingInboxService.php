<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\FindingInboxData;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * One page of the Findings tab (#18, #276): the rows of FindingLifecycleService::forPage() after
 * the filters, with the counts of the saved views and the options of the filters.
 *
 * shortcut: filters the project's rows in memory, as their order and check group come from PHP.
 * Move it to SQL when a project keeps more than a few thousand open findings.
 */
class FindingInboxService
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function paginate(array $rows, FindingInboxData $inbox, ?string $userId, CarbonImmutable $now): array
    {
        $all = new Collection($rows);
        $isMine = fn (array $row): bool => $userId !== null && ($row['lifecycle']['assignee']['id'] ?? null) === $userId;
        $isNew = fn (array $row): bool => CarbonImmutable::parse($row['lifecycle']['firstSeenAt'])->gte($now->subDay());
        $open = $all->filter(fn (array $row): bool => $row['lifecycle']['status'] === 'open');
        $search = mb_strtolower($inbox->search);

        $matching = $all->filter(fn (array $row): bool => ($inbox->status === 'all' || $row['lifecycle']['status'] === $inbox->status)
            && ($inbox->dismissalKind === null || ($row['lifecycle']['dismissal']['kind'] ?? null) === $inbox->dismissalKind->value)
            && (! $inbox->isMine || $isMine($row))
            && (! $inbox->isNewOnly || $isNew($row))
            && ($inbox->assignees === [] || in_array($row['lifecycle']['assignee']['id'] ?? 'none', $inbox->assignees, true))
            && ($inbox->severity === null || ($row['severity'] ?? null) === $inbox->severity->value)
            && ($inbox->category === null || $row['category'] === $inbox->category->value)
            && ($inbox->checkId === '' || $row['checkId'] === $inbox->checkId)
            && ($search === '' || str_contains(mb_strtolower(($row['subject'] ?? '').' '.($row['message'] ?? '').' '.($row['advisoryId'] ?? '')), $search)));

        if ($inbox->assigneeSortDirection !== null) {
            // Unassigned rows last when ascending, first when descending.
            $matching = $matching->sortBy(
                fn (array $row): array => [$row['lifecycle']['assignee'] === null ? 1 : 0, mb_strtolower($row['lifecycle']['assignee']['name'] ?? '')],
                descending: $inbox->assigneeSortDirection === 'desc',
            );
        }

        // Dismissing the last row of the last page leaves a page that no longer exists.
        $page = min($inbox->page, max(1, (int) ceil($matching->count() / $inbox->perPage)));
        $findings = new LengthAwarePaginator($matching->forPage($page, $inbox->perPage)->values(), $matching->count(), $inbox->perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);

        return [
            'findings' => $findings->withQueryString()->toArray(),
            'filters' => $inbox->filters(),
            'counts' => ['all' => $all->count(), 'open' => $open->count(), 'mine' => $open->filter($isMine)->count(), 'new' => $open->filter($isNew)->count()],
            // The filters' options come from every row, not from the page.
            'checks' => $all->map(fn (array $row): array => ['id' => $row['checkId'], 'name' => $row['checkName'] ?? null])->unique('id')->values()->all(),
            'categories' => $all->pluck('category')->unique()->values()->all(),
            'assignees' => $all->pluck('lifecycle.assignee')->filter()->unique('id')->values()->all(),
        ];
    }
}
