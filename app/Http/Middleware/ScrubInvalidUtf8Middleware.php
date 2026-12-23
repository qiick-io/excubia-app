<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Replaces bytes that are not valid UTF-8 in browser input (`?search=%FF`). Such text cannot be
 * echoed into the JSON page props and MySQL refuses to store it, so both answered HTTP 500.
 */
class ScrubInvalidUtf8Middleware extends TransformsRequest
{
    /**
     * @param  string  $key
     * @param  mixed  $value
     */
    protected function transform($key, $value): mixed
    {
        // A password is only hashed: changing it silently would weaken it.
        return is_string($value) && ! str_contains($key, 'password') ? mb_scrub($value, 'UTF-8') : $value;
    }
}
