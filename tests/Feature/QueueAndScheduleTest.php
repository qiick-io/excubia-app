<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;

it('gives every job less time than the queue waits before running it again', function (string $connection): void {
    // Laravel releases a reserved job after retry_after: a longer job timeout runs the job twice.
    $timeouts = [];
    foreach (File::files(app_path('Jobs')) as $file) {
        $job = 'App\\Jobs\\'.$file->getFilenameWithoutExtension();
        $timeouts[$job] = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? 0;
    }

    expect(max($timeouts))->toBeGreaterThan(0)
        ->toBeLessThan(config()->integer("queue.connections.{$connection}.retry_after"));
})->with(['database', 'redis', 'beanstalkd']);

it('schedules the OIDC logout revocation prune once', function (): void {
    $events = array_filter(
        app(Schedule::class)->events(),
        fn ($event): bool => str_contains((string) $event->command, 'oidc:prune-logout-revocations'),
    );

    expect($events)->toHaveCount(1);
});
