<?php

declare(strict_types=1);

namespace App\Traits;

trait RemovesDirectionOverridesTrait
{
    /**
     * Bidi embeddings, overrides and isolates make a text read as another one ("evil Tile" as
     * "eliT live") in lists and pickers. Right-to-left scripts do not need them.
     */
    private static function withoutDirectionOverrides(string $value): string
    {
        return preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? $value;
    }
}
