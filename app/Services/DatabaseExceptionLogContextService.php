<?php

declare(strict_types=1);

namespace App\Services;

use PDOException;
use Throwable;

/** Reduces database failures to diagnostic fields that cannot carry queries or bound values. */
final class DatabaseExceptionLogContextService
{
    /** @return array{exception_class: class-string<PDOException>, exception_code: string|null}|null */
    public static function forException(Throwable $exception): ?array
    {
        do {
            if ($exception instanceof PDOException) {
                $code = $exception->errorInfo[0] ?? $exception->getCode();

                return [
                    'exception_class' => $exception::class,
                    'exception_code' => (is_string($code) || is_int($code)) && preg_match('/\A(?:[A-Z0-9]{5}|[0-9]+)\z/D', (string) $code) === 1
                        ? (string) $code
                        : null,
                ];
            }
            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return null;
    }
}
