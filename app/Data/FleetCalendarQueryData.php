<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RuntimeSupportStatusEnum;
use Illuminate\Support\Str;

/**
 * Normalized URL values for the runtime support calendar and its filter bar.
 */
final readonly class FleetCalendarQueryData
{
    /**
     * @param  list<string>  $project
     * @param  list<string>  $group
     * @param  'name'|'deadline'  $sort
     * @param  'asc'|'desc'  $direction
     */
    private function __construct(
        public string $search,
        public array $project,
        public array $group,
        public ?RuntimeSupportStatusEnum $status,
        public string $deadline,
        public ?string $from,
        public ?string $to,
        public string $sort,
        public string $direction,
        public int $page,
        public int $perPage,
    ) {}

    /**
     * Ignore stale or malformed filters in shared URLs. A custom range needs two
     * valid inclusive dates, as in the shared date range picker.
     *
     * @param  array<string, mixed>  $query
     */
    public static function fromQuery(array $query, int $perPage): self
    {
        $status = $query['status'] ?? null;
        $deadline = $query['deadline'] ?? null;
        $from = self::date($query['from'] ?? null);
        $to = self::date($query['to'] ?? null);
        $isCustom = $deadline === 'custom' && $from !== null && $to !== null && $from <= $to;

        return new self(
            search: is_string($query['search'] ?? null) ? Str::limit(trim($query['search']), 255, '') : '',
            project: self::selection($query['project'] ?? null),
            group: self::selection($query['group'] ?? null),
            status: is_string($status) ? RuntimeSupportStatusEnum::tryFrom($status) : null,
            deadline: $isCustom || in_array($deadline, ['overdue', 'imminent', 'upcoming', 'near-or-ended', 'year'], true) ? $deadline : 'all',
            from: $isCustom ? $from : null,
            to: $isCustom ? $to : null,
            sort: ($query['sort'] ?? null) === 'name' ? 'name' : 'deadline',
            direction: ($query['direction'] ?? null) === 'desc' ? 'desc' : 'asc',
            page: max(1, (int) filter_var($query['page'] ?? null, FILTER_VALIDATE_INT)),
            perPage: $perPage,
        );
    }

    /** @return list<string> */
    private static function selection(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(explode(',', $value), static fn (string $item): bool => $item !== '')));
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }
}
