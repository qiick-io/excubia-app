<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A blocked purge on a real server database. The purge runs on a second connection, outside the
 * transaction of the test: the test commits one row, locks it, and removes it at the end.
 */
it('stops a purge that waits for a lock, restores the session and lets the next run continue', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    $default = DB::getDefaultConnection();
    config([
        'database.connections.purge' => config("database.connections.{$default}"),
        'database.connections.blocker' => config("database.connections.{$default}"),
        'cache.default' => 'database',
        // The purge lock shares the connection of the purge, as in production with a database cache.
        'cache.stores.database.connection' => 'purge',
        'cache.stores.database.lock_connection' => 'purge',
    ]);
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0]);
    $publicId = (string) Str::uuid();
    $blocker = DB::connection('blocker');
    $row = $blocker->table('activity_log')->where('public_id', $publicId);
    $blocker->table('activity_log')->insert([
        'public_id' => $publicId, 'log_name' => 'default', 'description' => 'blocked', 'schema_version' => Activity::currentSchemaVersion(),
        'is_erasure_record' => false, 'created_at' => now('UTC')->subDays(400), 'updated_at' => now('UTC')->subDays(400),
    ]);
    // Only the purge's own reads and writes move to the second connection.
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    $readLimit = fn (): mixed => DB::connection('purge')->scalar($isPostgres ? "select current_setting('lock_timeout')" : 'select @@session.innodb_lock_wait_timeout');
    $originalLimit = $readLimit();
    $limitsAtLockRelease = [];
    DB::listen(function (QueryExecuted $query) use (&$limitsAtLockRelease, $readLimit): void {
        if (preg_match('/^delete from .cache_locks. where .*owner/', $query->sql) === 1) {
            $limitsAtLockRelease[] = $readLimit();
        }
    });

    try {
        config(['activitylog.activity_model' => $purgeActivity::class]);
        $blocker->beginTransaction();
        (clone $row)->lockForUpdate()->first();
        $startedAt = microtime(true);

        expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
            ->and(microtime(true) - $startedAt)->toBeLessThan(15.0)
            ->and($readLimit())->toBe($originalLimit)
            // A stopped purge releases its lock, without the short limits of the purge.
            ->and($limitsAtLockRelease)->toBe([$originalLimit])
            ->and(DB::connection('purge')->table('cache_locks')->where('key', 'like', '%retention-purge%')->exists())->toBeFalse()
            ->and((clone $row)->exists())->toBeTrue();

        $blocker->rollBack();
        app(PurgeActivityLogAction::class)->execute();

        expect((clone $row)->exists())->toBeFalse()
            ->and(app(ActivityRetentionService::class)->lastPurge())->not->toBeNull();
    } finally {
        while ($blocker->transactionLevel() > 0) {
            $blocker->rollBack();
        }
        (clone $row)->delete();
        DB::connection('purge')->table('activity_log')->where('event', 'activity_purged')->delete();
        DB::purge('purge');
        DB::purge('blocker');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');

it('restores the session and stops limiting it when the setup fails halfway', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    config([
        'database.connections.purge' => config('database.connections.'.DB::getDefaultConnection()),
        'cache.default' => 'database',
        'audit.prune.max_seconds_per_run' => 1,
    ]);
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    $connection = DB::connection('purge');
    $readLimits = fn (): array => (array) $connection->selectOne($isPostgres
        ? "select current_setting('lock_timeout') as lock_wait, current_setting('statement_timeout') as statement"
        : 'select @@session.innodb_lock_wait_timeout as lock_wait, @@session.lock_wait_timeout as metadata_wait, @@session.max_execution_time as statement');
    $originalLimits = $readLimits();
    $limitsAtFailure = null;
    $lastLimit = $isPostgres ? 'set session statement_timeout' : 'set session max_execution_time';
    $connection->beforeExecuting(function (string $query) use (&$limitsAtFailure, $readLimits, $lastLimit): void {
        if ($limitsAtFailure === null && str_starts_with($query, $lastLimit)) {
            $limitsAtFailure = $readLimits();

            throw new RuntimeException('Setup failed halfway.');
        }
    });

    try {
        config(['activitylog.activity_model' => $purgeActivity::class]);

        expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(RuntimeException::class, 'Setup failed halfway.')
            ->and($limitsAtFailure['lock_wait'])->not->toBe($originalLimits['lock_wait'])
            ->and($readLimits())->toBe($originalLimits);

        // Past the deadline of the failed run, the connection still serves activity queries.
        usleep(1_100_000);
        expect($connection->table('activity_log')->where('event', 'activity_purged')->count())->toBe(1)
            ->and($readLimits())->toBe($originalLimits);
    } finally {
        $connection->table('activity_log')->where('event', 'activity_purged')->delete();
        DB::purge('purge');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no session limits.');
