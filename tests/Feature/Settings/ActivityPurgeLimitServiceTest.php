<?php

declare(strict_types=1);

use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use App\Services\ActivityPurgeLimitService;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/**
 * The session handling of the purge limits on every engine, over a connection that records the
 * MySQL session statements. ActivityPurgeLockTimeoutTest covers the real server timeouts.
 */
function recordingPurgeConnection(): SQLiteConnection
{
    $connection = new class(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'purge']) extends SQLiteConnection
    {
        /** @var list<string> */
        public array $sessionStatements = [];

        public bool $canRestore = true;

        public function getDriverName(): string
        {
            return 'mysql';
        }

        public function scalar($query, $bindings = [], $useReadPdo = true): string
        {
            return '50';
        }

        public function statement($query, $bindings = []): bool
        {
            if (! $this->canRestore) {
                throw new RuntimeException('Restoring failed.');
            }

            $this->sessionStatements[] = $query;

            return true;
        }
    };
    $connection->getPdo()->exec('create table activity_log (id integer); create table cache_locks (id integer)');
    config(['database.connections.purge' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::extend('purge', fn (): SQLiteConnection => $connection);
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    config(['activitylog.activity_model' => $purgeActivity::class]);

    return $connection;
}

it('limits the session for activity statements and restores it for any other', function (): void {
    $connection = recordingPurgeConnection();
    $limits = ['set session innodb_lock_wait_timeout = 5', 'set session lock_wait_timeout = 5', 'set session max_execution_time = 10000'];
    $originals = ['set session innodb_lock_wait_timeout = 50', 'set session lock_wait_timeout = 50', 'set session max_execution_time = 50'];

    app(ActivityPurgeLimitService::class)->run(function () use ($connection, $limits, $originals): void {
        $connection->table('activity_log')->count();
        $connection->table('activity_log')->count();
        expect($connection->sessionStatements)->toBe($limits);

        $connection->table('cache_locks')->count();
        expect($connection->sessionStatements)->toBe([...$limits, ...$originals]);

        $connection->table('activity_log')->count();
    });

    expect($connection->sessionStatements)->toBe([...$limits, ...$originals, ...$limits, ...$originals]);
});

it('drops and reports a session it cannot restore', function (): void {
    Exceptions::fake();
    $connection = recordingPurgeConnection();

    app(ActivityPurgeLimitService::class)->run(function () use ($connection): void {
        $connection->table('activity_log')->count();
        $connection->canRestore = false;
    });

    expect($connection->getRawPdo())->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $failure): bool => $failure->getMessage() === 'Restoring failed.');
});

it('tells a database timeout from any other query failure', function (string $sqlState, int $code, string $expected): void {
    $databaseFailure = new PDOException('Statement failed.');
    $databaseFailure->errorInfo = [$sqlState, $code, 'Statement failed.'];
    $failure = new QueryException('purge', 'delete from activity_log', [], $databaseFailure);

    expect(fn () => app(ActivityPurgeLimitService::class)->run(fn () => throw $failure))->toThrow($expected);
})->with([
    'MySQL lock wait' => ['HY000', 1205, ActivityPurgeStoppedException::class],
    'MySQL statement' => ['HY000', 3024, ActivityPurgeStoppedException::class],
    'PostgreSQL lock wait' => ['55P03', 7, ActivityPurgeStoppedException::class],
    'PostgreSQL statement' => ['57014', 7, ActivityPurgeStoppedException::class],
    'missing table' => ['42S02', 1146, QueryException::class],
]);
