<?php

declare(strict_types=1);

use App\Actions\PurgeActivityLogAction;
use App\Actions\ReconcileAlertWebhookHistoryAction;
use App\Jobs\RecordQueueHeartbeatJob;
use App\Services\QueueBurstService;
use App\Services\SelfMonitoringService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The frequent tasks share one interval and start at the same minutes as the hourly and daily ones,
// so a database that suspends when idle sleeps in between. No task may run more often than this.
$backgroundMinutes = config()->integer('excubia.background_interval_minutes', 15);
$everyBackgroundInterval = ($backgroundMinutes === 1 ? '*' : '*/'.$backgroundMinutes).' * * * *';

// The packages schedule these themselves, every minute (excubia-core before 1.0.0-rc.4) and every five.
foreach (Schedule::events() as $event) {
    if (preg_match('/ excubia:heartbeat$/', (string) $event->command) === 1
        || ($backgroundMinutes > 5 && preg_match('/ mcp-oauth:complete-revocations$/', (string) $event->command) === 1)) {
        $event->cron($everyBackgroundInterval);
    }
}

// Activity log retention: qiick/laravel-audit's purge with the policy of Settings → General;
// nothing else deletes activity. Scheduled here, with the package's own schedule off
// (config/audit.php), to record the result. The package bounds each run (`audit.prune`: 20,000
// rows, 30 seconds, and short lock and statement timeouts), and the next one continues.
// The overlap lock expires after 10 minutes, well past the longest run, in case a run is killed.
Schedule::call(fn () => app(PurgeActivityLogAction::class)->execute())->name('audit:prune')
    ->dailyAt('03:00')->timezone('UTC')->withoutOverlapping(10)->onOneServer();

// Keeps the newest reports of each project (setting "Reports kept per project").
Schedule::command('excubia:prune-reports')->daily()->withoutOverlapping()->onOneServer();

// User erasures (#381) interrupted or failed after their lock-out: resumed from their snapshot.
Schedule::command('excubia:resume-erasures')->hourly()->withoutOverlapping()->onOneServer();

// Runtime aggregates and exception groups past their retention (#48, #49), and in-app
// notifications older than 30 days (#296).
Schedule::command('excubia:prune-telemetry')->daily()->withoutOverlapping()->onOneServer();

// Runtime minutes past the per-minute window folded into hourly rows (#212).
Schedule::command('excubia:downsample-runtime')->hourly()->withoutOverlapping();

// Excubia checks itself and stores the report on the system project (#70).
Schedule::command('excubia:system-report')->daily();

// Excubia's own runtime and exceptions, moved from the core's buffers to the system project (#84).
Schedule::command('excubia:system-telemetry')->cron($everyBackgroundInterval)->when(fn (): bool => app(SelfMonitoringService::class)->isEnabled());

// Alerts (#22): one project.stale per project that stopped reporting.
Schedule::command('excubia:alert-stale')->hourly()->onOneServer();

// End-of-life alerts (#157): thresholds crossed by the calendar, not by a new report.
Schedule::command('excubia:alert-eol')->daily()->onOneServer();

// Schedule monitoring (#110): late, missed and failed scheduled tasks of the projects; and the
// health alerts (#143) that need a clock: servers that stopped sending health samples.
Schedule::command('excubia:evaluate-schedules')->cron($everyBackgroundInterval)->withoutOverlapping();

// Optional runtime alert rules (#107, #114): cache hit ratio, failed mails and notifications, log
// spikes; and the AI usage rules (#129): monthly budget, spend spike, error rate.
Schedule::command('excubia:evaluate-runtime-alerts')->cron($backgroundMinutes > 15 ? $everyBackgroundInterval : '*/15 * * * *')->withoutOverlapping();

// Weekly email digest (#114) for the users who turned it on.
Schedule::command('excubia:send-digests')->weeklyOn(1, '08:00')->onOneServer();

// Alert webhook (qiick/laravel-outbound): the first attempt is queued when the alert is stored;
// this run sends the retries.
Schedule::command('outbound:work-deliveries')->cron($everyBackgroundInterval)->withoutOverlapping()->onOneServer();
// Clears delivery bodies after 30 days and settled delivery rows after 90 (package defaults);
// then alerts whose delivery the prune gave up on, or already deleted, stop reading `queued`.
// Excubia schedules it itself for that callback, so the package's own schedule is off
// (config/outbound.php `webhooks.schedule`).
Schedule::command('outbound:prune-deliveries')->daily()->onOneServer()
    ->after(fn () => app(ReconcileAlertWebhookHistoryAction::class)->execute());

Schedule::command('excubia:prune-browser-sessions')->daily()->withoutOverlapping()->onOneServer();

// Expired OAuth tokens and codes of AI clients. The window covers the refresh token lifetime, and
// revoked rows stay until they expire: laravel-mcp-oauth needs both to detect a reused refresh token.
$oauthPurgeDays = max(30, (int) config('mcp-oauth.refresh_token_ttl_days'));
Schedule::command('passport:purge', ['--expired', '--hours='.$oauthPurgeDays * 24])->daily()->withoutOverlapping()->onOneServer();

// Personal API keys (#351): warn owners once when a key enters its expiry notice window
// (qiick/laravel-api-keys, claim-leased so overlapping runs cannot send twice).
Schedule::command('api-keys:notify-expiring')->daily();

// Queue worker heartbeat for the System page (#117); the scheduler's own is excubia-core's excubia:heartbeat.
Schedule::job(new RecordQueueHeartbeatJob)->cron($everyBackgroundInterval);

// Without a permanent worker (`excubia.queue_runner`), the scheduler works the queue. Last, so the
// jobs the tasks above queued go out in the same run. The lock outlives the longest run.
if (config('excubia.queue_runner') === 'scheduler') {
    Schedule::command(QueueBurstService::COMMAND)->cron($everyBackgroundInterval)->withoutOverlapping(10);
}
