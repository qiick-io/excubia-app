<?php

declare(strict_types=1);

namespace App\Data;

/** Route table controls need to run before the result limit so the KPI links find their rows. */
final readonly class RuntimeRoutesQueryData
{
    private function __construct(
        public string $sortColumn,
        public bool $isDescending,
        public bool $isErrorsOnly,
    ) {}

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        return new self(
            sortColumn: match ($query['route_sort'] ?? null) {
                'errors' => 'errors',
                'average_ms' => 'averageMs',
                'max_ms' => 'maxMs',
                default => 'count',
            },
            isDescending: ($query['route_direction'] ?? null) !== 'asc',
            isErrorsOnly: ($query['server_errors'] ?? null) === '1',
        );
    }
}
