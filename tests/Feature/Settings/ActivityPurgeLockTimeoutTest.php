<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Models\Activity;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const PURGE_TRANSACTION_ATTEMPTS = 3;

const PURGE_OVERHEAD_SECONDS = 5;

/**
 * A blocked purge on a real server database. The purge runs on a second connection, outside the
 * transaction of the test: the test commits one row, locks it, and removes it at the end.
 */
it('stops a purge that waits for a lock, restores the session and lets the next run continue', function (string $lockTable): void {
    $isPostgres = DB::getDriverName() === 'pgsql';

    if ($lockTable === 'ACTIVITY_LOG' && ! $isPostgres) {
        $this->markTestSkipped('MySQL can treat table names that differ only by case as one table.');
    }

    $default = DB::getDefaultConnection();
    config([
        'database.connections.purge' => config("database.connections.{$default}"),
        'database.connections.blocker' => config("database.connections.{$default}"),
        'cache.default' => 'database',
        // The purge lock shares the connection of the purge, as in production with a database cache.
        'cache.stores.database.connection' => 'purge',
        'cache.stores.database.lock_connection' => 'purge',
        'cache.stores.database.lock_table' => $lockTable,
    ]);
    // Created outside the transaction of the test: MySQL would commit it.
    $hasCustomLockTable = $lockTable !== 'cache_locks';
    if ($hasCustomLockTable) {
        Schema::connection('blocker')->create($lockTable, function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }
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
    // Raw PDO: a query through Laravel would itself make the purge restore the session.
    $readLimit = fn (): mixed => DB::connection('purge')->getPdo()->query($isPostgres ? "select current_setting('lock_timeout')" : 'select @@session.innodb_lock_wait_timeout')->fetchColumn();
    $originalLimit = $readLimit();
    $limitsAtLockRelease = [];
    DB::listen(function (QueryExecuted $query) use (&$limitsAtLockRelease, $readLimit, $lockTable): void {
        if (preg_match("/^delete from .{$lockTable}. where .*owner/", $query->sql) === 1) {
            $limitsAtLockRelease[] = $readLimit();
        }
    });

    try {
        config(['activitylog.activity_model' => $purgeActivity::class]);
        $blocker->beginTransaction();
        (clone $row)->lockForUpdate()->first();
        $startedAt = microtime(true);

        expect(fn () => app(PurgeActivityLogAction::class)->execute())->toThrow(QueryException::class)
            ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'hasRemainingWork' => true])
            // The package tries its prune transaction three times; MySQL retries a lock wait timeout, far below its 50-second default.
            ->and(microtime(true) - $startedAt)->toBeLessThan(PURGE_TRANSACTION_ATTEMPTS * config('audit.prune.lock_timeout_seconds') + PURGE_OVERHEAD_SECONDS)
            ->and($readLimit())->toBe($originalLimit)
            // A stopped purge releases its lock, without the short limits of the purge.
            ->and($limitsAtLockRelease)->toBe([$originalLimit])
            ->and(DB::connection('purge')->table($lockTable)->where('key', 'like', '%retention-purge%')->exists())->toBeFalse()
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
        if ($hasCustomLockTable) {
            Schema::connection('blocker')->drop($lockTable);
        }
        DB::purge('purge');
        DB::purge('blocker');
    }
})->with(['cache_locks', 'activity_log_locks', 'ACTIVITY_LOG'])->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');
