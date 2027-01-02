<?php

declare(strict_types=1);

namespace App\Data;

use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/** Navigation for collections ordered by name and public UUID. */
final readonly class PortfolioPageData
{
    /** Reject malformed bookmarks before Laravel builds the keyset predicates. */
    public static function cursor(mixed $value): Cursor|string
    {
        $cursor = is_string($value) && strlen($value) <= 1024 ? Cursor::fromEncoded($value) : null;
        $parameters = $cursor?->toArray() ?? [];

        return $cursor !== null && is_string($parameters['name'] ?? null)
            && Str::isUuid($parameters['public_id'] ?? '') && is_bool($parameters['_pointsToNextItems'] ?? null) ? $cursor : '';
    }

    /**
     * The same check for any keyset ordered by text columns and the public UUID last.
     *
     * @param  list<string>  $textColumns
     */
    public static function keysetCursor(mixed $value, array $textColumns = []): Cursor|string
    {
        $cursor = is_string($value) && strlen($value) <= 1024 ? Cursor::fromEncoded($value) : null;
        $parameters = $cursor?->toArray() ?? [];
        $isValid = $cursor !== null && Str::isUuid($parameters['public_id'] ?? '') && is_bool($parameters['_pointsToNextItems'] ?? null)
            && array_keys($parameters) === [...$textColumns, 'public_id', '_pointsToNextItems'];

        foreach ($textColumns as $column) {
            $isValid = $isValid && is_string($parameters[$column] ?? null);
        }

        return $isValid && $cursor !== null ? $cursor : '';
    }

    /**
     * @param  CursorPaginator<int, mixed>|LengthAwarePaginator<int, mixed>  $page
     * @return array{shown: int, total: int, previous: string|null, next: string|null}
     */
    public static function links(CursorPaginator|LengthAwarePaginator $page, int $total): array
    {
        return ['shown' => $page->count(), 'total' => $total, 'previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()];
    }
}
