<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

it('logs only the database class and code even when a personal-data failure is wrapped', function () {
    Log::spy();
    $driverException = new PDOException('Driver failure with person@example.test');
    $driverException->errorInfo = ['23000', 19, 'Bound value person@example.test'];
    $queryException = new QueryException(
        'sqlite',
        'update users set email = ?',
        ['person@example.test'],
        $driverException,
    );

    report($queryException);
    report(new RuntimeException('Update failed for person@example.test', previous: $queryException));
    report(new RuntimeException('Unrelated failure'));

    Log::shouldHaveReceived('error')->with('Database operation failed.', [
        'exception_class' => QueryException::class,
        'exception_code' => '23000',
    ])->twice();
    Log::shouldHaveReceived('error')->with('Unrelated failure', Mockery::type('array'))->once();
    Log::shouldHaveReceived('error')->times(3);
});
