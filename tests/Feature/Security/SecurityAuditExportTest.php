<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\User;
use App\Providers\SecurityAuditServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;

it('exports committed security events using only correlatable metadata', function () {
    $causer = User::factory()->create();
    $subject = User::factory()->create();
    $handler = new TestHandler;
    $handler->setFormatter(new JsonFormatter);
    $logger = new Logger('security-audit', [$handler]);
    Log::shouldReceive('channel')->once()->with('security-audit')->andReturn($logger);

    config(['logging.security_audit_export' => true]);
    app()->register(SecurityAuditServiceProvider::class, force: true);

    activity('default')->event('updated')->log('Updated a record');
    expect(fn () => DB::transaction(function (): void {
        activity('auth')->event('failed')->log('Rolled back');
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    Route::get('/test-audit-export', function () use ($causer, $subject) {
        $activity = DB::transaction(fn () => activity('auth')->event('login')
            ->causedBy($causer)->performedOn($subject)
            ->withProperties(['ip' => '192.0.2.1', 'email' => 'private@example.com', 'password' => 'unsafe-value'])
            ->log('Private description'));

        return response()->json(['public_id' => $activity->public_id]);
    });

    $response = $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1', 'HTTP_USER_AGENT' => 'Private browser'])
        ->getJson('/test-audit-export')->assertOk();
    $activity = Activity::query()->where('public_id', $response->json('public_id'))->sole();
    $storedAttributes = $activity->getRawOriginal();
    ksort($storedAttributes, SORT_STRING);
    expect($handler->getRecords())->toHaveCount(1);
    $record = json_decode($handler->getRecords()[0]->formatted, true, flags: JSON_THROW_ON_ERROR);
    expect($record['message'])->toBe('excubia.security_audit')
        ->and($record['context'])->toEqual([
            'public_id' => $activity->public_id,
            'request_id' => $activity->request_id,
            'log_name' => 'auth',
            'event' => 'login',
            'occurred_at' => $activity->created_at->toISOString(),
            'causer_type' => $causer->getMorphClass(),
            'causer_public_id' => $causer->public_id,
            'subject_type' => $subject->getMorphClass(),
            'subject_public_id' => $subject->public_id,
            'source_ip' => '2001:db8::1',
            'record_sha256' => hash('sha256', json_encode($storedAttributes, JSON_THROW_ON_ERROR)),
        ]);
});

it('leaves export disabled unless the operator enables it', function () {
    Log::shouldReceive('channel')->with('security-audit')->never();

    activity('auth')->event('login')->log('User logged in');
});
