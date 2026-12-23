<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Concurrency;

/**
 * Works the queue in a short run instead of a permanent worker, which polls the database every
 * few seconds and never lets it sleep (`excubia.queue_runner` = `scheduler`). The scheduler
 * starts one run per background interval (routes/console.php); a web request that queued a job
 * starts one after its response, so an assistant reply or a password mail does not wait.
 */
class QueueBurstService
{
    /** Stops when the queue is empty, or after the job running at four minutes. */
    public const string COMMAND = 'queue:work --stop-when-empty --tries=3 --max-time=240';

    /** One detached run per request, however many jobs it queued. */
    public function startAfterResponse(): void
    {
        Concurrency::driver('process')
            ->defer(static fn (): int => Artisan::call(self::COMMAND))
            ->name('excubia:queue-burst')
            ->always();
    }
}
