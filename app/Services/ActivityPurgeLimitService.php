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
 * refuses to start statements past the budget and gives them short database timeouts.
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
        /** @var array<string, string>|null $originalSettings null while the session has its own limits */
        $originalSettings = null;
        $this->limitActivityStatements($connection, $isRunning, $originalSettings);

        try {
            return $purge();
        } catch (QueryException $failure) {
            throw $this->isTimeout($failure)
                ? new ActivityPurgeStoppedException('The activity log purge stopped: a statement reached its database timeout.', previous: $failure)
                : $failure;
        } finally {
            $isRunning = false;
            $this->restoreSession($connection, $originalSettings ?? []);
        }
    }

    /**
     * Applies the deadline and the session limits to statements on the activity table only. A
     * database cache can share this connection: a limit that failed the release of the purge lock
     * would leave it held for 24 hours.
     *
     * Laravel cannot unregister the hook, so it stays inert once `$isRunning` is false.
     *
     * @param  array<string, string>|null  $originalSettings
     */
    private function limitActivityStatements(Connection $connection, bool &$isRunning, ?array &$originalSettings): void
    {
        $table = Activity::newConfiguredModel()->getTable();
        $deadline = hrtime(true) + config()->integer('audit.prune.max_seconds_per_run') * self::NANOSECONDS_PER_SECOND;
        $hasStartedDeleting = false;

        $connection->beforeExecuting(function (string $query) use ($connection, &$isRunning, &$originalSettings, &$hasStartedDeleting, $table, $deadline): void {
            if (! $isRunning) {
                return;
            }

            $isActivityStatement = str_contains($query, $table);

            if ($isActivityStatement) {
                // After the first delete the package itself starts no batch past the budget.
                $grace = $hasStartedDeleting ? self::GRACE_SECONDS * self::NANOSECONDS_PER_SECOND : 0;

                if (hrtime(true) >= $deadline + $grace) {
                    throw new ActivityPurgeStoppedException('The activity log purge stopped at its time limit.');
                }

                $hasStartedDeleting = $hasStartedDeleting || str_starts_with($query, 'delete');
            }

            if ($isActivityStatement === ($originalSettings !== null)) {
                return;
            }

            // The statements that change the session run through this hook too.
            $isRunning = false;

            try {
                if ($isActivityStatement) {
                    $originalSettings = $this->readSession($connection);
                    $this->setSession($connection, self::SESSION_LIMITS[$connection->getDriverName()] ?? []);
                } else {
                    $this->restoreSession($connection, $originalSettings ?? []);
                    $originalSettings = null;
                }
            } finally {
                $isRunning = true;
            }
        });
    }

    /** @return array<string, string> the values to restore */
    private function readSession(Connection $connection): array
    {
        $isPostgres = $connection->getDriverName() === 'pgsql';
        $settings = [];

        foreach (array_keys(self::SESSION_LIMITS[$connection->getDriverName()] ?? []) as $name) {
            $value = $connection->scalar($isPostgres ? "select current_setting('{$name}')" : "select @@session.{$name}", useReadPdo: false);
            $settings[$name] = is_scalar($value) ? (string) $value : '0';
        }

        return $settings;
    }

    /** @param array<string, string> $originalSettings */
    private function restoreSession(Connection $connection, array $originalSettings): void
    {
        try {
            $this->setSession($connection, $originalSettings);
        } catch (Throwable $failure) {
            // A session that keeps the short limits must not serve other work.
            report($failure);
            $connection->disconnect();
        }
    }

    /** @param array<string, string> $settings */
    private function setSession(Connection $connection, array $settings): void
    {
        foreach ($settings as $name => $value) {
            $connection->statement($connection->getDriverName() === 'pgsql'
                ? "set session {$name} = '{$value}'"
                : "set session {$name} = {$value}");
        }
    }

    private function isTimeout(QueryException $failure): bool
    {
        return in_array($failure->errorInfo[1] ?? null, self::TIMEOUT_ERROR_CODES, true)
            || in_array($failure->errorInfo[0] ?? null, self::TIMEOUT_SQL_STATES, true);
    }
}
