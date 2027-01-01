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
     * @param  CursorPaginator<int, mixed>|LengthAwarePaginator<int, mixed>  $page
     * @return array{shown: int, total: int, previous: string|null, next: string|null}
     */
    public static function links(CursorPaginator|LengthAwarePaginator $page, int $total): array
    {
        return ['shown' => $page->count(), 'total' => $total, 'previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()];
    }
}
