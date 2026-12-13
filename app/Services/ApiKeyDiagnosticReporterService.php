<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;
use UnexpectedValueException;

use function Illuminate\Support\defer;

/**
 * The exception reporter qiick/laravel-api-keys calls. A stored-data diagnostic (a malformed
 * `ip_allowlist`, `scopes` or `restrictions`) is raised while the request is refused, and for the
 * allowlist only when the prefix exists: reporting it inline would make that refusal do log I/O an
 * unknown prefix never does. Every report therefore runs after the response, and a stored-data
 * diagnostic at most once per key and problem per hour, so a flood of requests cannot flood the log.
 */
final class ApiKeyDiagnosticReporterService
{
    /** One report per key and problem per hour is enough to act on. */
    private const int STORED_DATA_REPORT_INTERVAL_SECONDS = 3600;

    public function __invoke(Throwable $exception): void
    {
        // Deferred even for a refused (4xx) response.
        defer(static function () use ($exception): void {
            // The package names the key and the problem in the message, so it is the throttle key.
            if ($exception instanceof UnexpectedValueException
                && ! Cache::add('api-keys:stored-data-diagnostic:'.hash('sha256', $exception->getMessage()), true, self::STORED_DATA_REPORT_INTERVAL_SECONDS)) {
                return;
            }

            report($exception);
        }, always: true);
    }
}
