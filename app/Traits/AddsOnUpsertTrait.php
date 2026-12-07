<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;

/**
 * The update expression of an additive upsert: the stored value plus the incoming one, done by
 * the database so concurrent pushes add up atomically on SQLite, MySQL and PostgreSQL alike.
 * Shared by the hourly runtime rollups (#137) and the daily AI usage (#129).
 */
trait AddsOnUpsertTrait
{
    /**
     * @param  literal-string  $table
     * @param  literal-string  $column
     * @param  bool  $isNullable  a null side is read as zero only when the other side has a value
     * @param  int|null  $ceiling  optional bound for non-negative counters
     */
    private function addOnUpsert(Connection $connection, string $table, string $column, bool $isNullable = false, ?int $ceiling = null): Expression
    {
        $stored = "{$table}.{$column}";
        $incoming = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->getConfig('use_upsert_alias') ? "laravel_upsert_alias.{$column}" : "values({$column})",
            default => "excluded.{$column}",
        };

        $sum = $isNullable
            ? "case when {$stored} is null and {$incoming} is null then null else coalesce({$stored}, 0) + coalesce({$incoming}, 0) end"
            : "{$stored} + {$incoming}";

        if ($ceiling !== null) {
            /** @var literal-string $cappedSum identifiers are literals and the ceiling is an integer */
            $cappedSum = "case when {$stored} > {$ceiling} - {$incoming} then {$ceiling} else {$sum} end";

            return $connection->raw($cappedSum);
        }

        return $connection->raw($sum);
    }
}
