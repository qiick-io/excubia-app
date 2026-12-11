<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\SeverityEnum;
use Illuminate\Support\Str;

/** Project list filters use the same public project and group identifiers as Fleet. */
final readonly class ProjectListFilterData
{
    /**
     * @param  list<string>  $project
     * @param  list<string>  $group
     * @param  list<string>  $severity
     */
    public function __construct(
        public array $project,
        public array $group,
        public array $severity,
        public ?string $staleness,
    ) {}

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        return new self(
            project: self::selection($query['project'] ?? null),
            group: array_values(array_filter(self::selection($query['group'] ?? null), Str::isUuid(...))),
            severity: array_values(array_intersect(self::selection($query['severity'] ?? null), SeverityEnum::values())),
            staleness: ($query['staleness'] ?? null) === 'stale' ? 'stale' : null,
        );
    }

    /** @return list<string> */
    private static function selection(mixed $value): array
    {
        return is_string($value)
            ? array_values(array_unique(array_filter(explode(',', $value), fn (string $item): bool => $item !== '')))
            : [];
    }
}
