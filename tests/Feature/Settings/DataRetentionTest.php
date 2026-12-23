<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('schedules alert and digest commands on one server', function (string $command) {
    $events = collect(app(Schedule::class)->events());
    $scheduled = $events->sole(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($scheduled->onOneServer)->toBeTrue();
})->with(['excubia:alert-stale', 'excubia:alert-eol', 'excubia:send-digests']);
