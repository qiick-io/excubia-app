<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Bounds how long the scheduled activity log purge holds the scheduler. qiick/laravel-audit checks
 * its own time budget only after the first delete and cannot stop a blocked statement, so this
 * refuses to start statements past the budget and gives the session short database timeouts.
 *
 * shortcut: MySQL has no time limit for a running DELETE, only for its lock waits, and a statement
 * retried after a lost connection runs without the session limits. Move this into the package when
 * it checks the budget before every statement.
 */
class ActivityPurgeLimitService
{
    /** Time past the budget for a batch that already started to finish and be counted. */
    private const int GRACE_SECONDS = 10;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** Lock waits end after 5 seconds and statements after 10, in the unit of each setting. */
    private const array SESSION_LIMITS = [
        'mysql' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_execution_time' => '10000'],
        'mariadb' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_statement_time' => '10'],
        'pgsql' => ['lock_timeout' => '5s', 'statement_timeout' => '10s'],
    ];

    /** MySQL and MariaDB lock wait and statement timeouts. */
    private const array TIMEOUT_ERROR_CODES = [1205, 1969, 3024];

    /** PostgreSQL statement and lock timeouts. */
    private const array TIMEOUT_SQL_STATES = ['57014', '55P03'];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $purge
     * @return TResult
     *
     * @throws ActivityPurgeStoppedException when the purge reached its deadline or a database timeout
     */
    public function run(Closure $purge): mixed
    {
        $connection = Activity::newConfiguredModel()->getConnection();
        $isRunning = true;
        $this->stopAtDeadline($connection, $isRunning);
        $originalSettings = $this->applySessionLimits($connection);

        try {
            return $purge();
        } catch (QueryException $failure) {
            throw $this->isTimeout($failure)
                ? new ActivityPurgeStoppedException('The activity log purge stopped: a statement reached its database timeout.', previous: $failure)
                : $failure;
        } finally {
            $isRunning = false;
            $this->restoreSession($connection, $originalSettings);
        }
    }

    /** Laravel cannot unregister the hook, so it stays inert once `$isRunning` is false. */
    private function stopAtDeadline(Connection $connection, bool &$isRunning): void
    {
        $table = Activity::newConfiguredModel()->getTable();
        $deadline = hrtime(true) + config()->integer('audit.prune.max_seconds_per_run') * self::NANOSECONDS_PER_SECOND;
        $hasStartedDeleting = false;

        $connection->beforeExecuting(function (string $query) use (&$isRunning, &$hasStartedDeleting, $table, $deadline): void {
            // Other statements, such as the release of the purge lock in a database cache, always run.
            if (! $isRunning || ! str_contains($query, $table)) {
                return;
            }

            // After the first delete the package itself starts no batch past the budget.
            $grace = $hasStartedDeleting ? self::GRACE_SECONDS * self::NANOSECONDS_PER_SECOND : 0;

            if (hrtime(true) >= $deadline + $grace) {
                throw new ActivityPurgeStoppedException('The activity log purge stopped at its time limit.');
            }

            $hasStartedDeleting = $hasStartedDeleting || str_starts_with($query, 'delete');
        });
    }

    /** @return array<string, string> the values to restore */
    private function applySessionLimits(Connection $connection): array
    {
        $isPostgres = $connection->getDriverName() === 'pgsql';
        $originalSettings = [];

        foreach (self::SESSION_LIMITS[$connection->getDriverName()] ?? [] as $name => $limit) {
            $value = $connection->scalar($isPostgres ? "select current_setting('{$name}')" : "select @@session.{$name}", useReadPdo: false);
            $originalSettings[$name] = is_scalar($value) ? (string) $value : '0';
            $this->setSession($connection, $name, $limit);
        }

        return $originalSettings;
    }

    /** @param array<string, string> $originalSettings */
    private function restoreSession(Connection $connection, array $originalSettings): void
    {
        try {
            foreach ($originalSettings as $name => $value) {
                $this->setSession($connection, $name, $value);
            }
        } catch (Throwable $failure) {
            // A session that keeps the short limits must not serve other work.
            report($failure);
            $connection->disconnect();
        }
    }

    private function setSession(Connection $connection, string $name, string $value): void
    {
        $connection->statement($connection->getDriverName() === 'pgsql'
            ? "set session {$name} = '{$value}'"
            : "set session {$name} = {$value}");
    }

    private function isTimeout(QueryException $failure): bool
    {
        return in_array($failure->errorInfo[1] ?? null, self::TIMEOUT_ERROR_CODES, true)
            || in_array($failure->errorInfo[0] ?? null, self::TIMEOUT_SQL_STATES, true);
    }
}
