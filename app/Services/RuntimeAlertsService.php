<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertEventEnum;
use App\Enums\RuntimeTypeEnum;
use App\Models\AlertLog;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use Illuminate\Support\Facades\Date;

/**
 * The optional runtime alert rules (#107, #114), over the project's last hour of runtime
 * aggregates, each off until set in Settings → Integrations:
 * - `runtime.cache_hit_ratio_low`: a cache store's hit ratio is under the threshold, with at
 *   least MIN_CACHE_LOOKUPS lookups;
 * - `runtime.delivery_failed`: a mailable or notification failed;
 * - `runtime.log_spike`: a log channel wrote at least the threshold of error-level entries;
 * - `billing.webhook_failures` (#178): a billing provider's webhooks failed (5xx, the provider
 *   retries them) at least the threshold of times;
 * - `billing.payment_failed` (#178): a billing provider reported failed payments;
 * - `auth.failed_login_spike` (#180): an auth guard saw at least the threshold of failed logins;
 * - `scout.index_failures` (#184): a searchable model's Scout index jobs failed at least the
 *   threshold of times (the search index drifts from the database).
 * Counts are estimated (`count / sample_rate`). Each subject alerts at most once per hour: the
 * alert history is the cooldown.
 *
 * ponytail: a fixed threshold per hour, not a baseline; compare with the previous days if
 * fixed thresholds prove noisy.
 */
class RuntimeAlertsService
{
    public const MIN_CACHE_LOOKUPS = 100;

    private const ERROR_LOG_LEVELS = ['emergency', 'alert', 'critical', 'error'];

    /** The dimension that names a series of each type the rules read. */
    private const SERIES_DIMENSIONS = [
        RuntimeTypeEnum::Cache->value => 'store',
        RuntimeTypeEnum::Mail->value => 'mailable',
        RuntimeTypeEnum::Notification->value => 'notification',
        RuntimeTypeEnum::LogLevel->value => 'channel',
        RuntimeTypeEnum::BillingWebhook->value => 'provider',
        RuntimeTypeEnum::Auth->value => 'guard',
        RuntimeTypeEnum::Scout->value => 'model',
    ];

    /** The runtime rows one ID page of the hour holds. */
    private const ROW_PAGE_SIZE = 1000;

    public function __construct(
        private SettingsRepositoryService $settings,
        private AlertDispatcherService $alerts,
    ) {}

    /**
     * Whether at least one rule is on, so the scheduled command can skip the projects.
     */
    public function hasRules(): bool
    {
        return $this->settings->alertCacheHitRatioBelow() !== null
            || $this->settings->shouldAlertDeliveryFailures()
            || $this->settings->alertLogSpikePerHour() !== null
            || $this->settings->alertBillingWebhookFailuresPerHour() !== null
            || $this->settings->shouldAlertBillingPaymentFailures()
            || $this->settings->alertAuthFailedLoginsPerHour() !== null
            || $this->settings->alertScoutIndexFailuresPerHour() !== null;
    }

    /**
     * Sends the alerts of the rules that are on; returns how many went to the dispatcher.
     */
    public function evaluate(Project $project): int
    {
        $totals = $this->totals($project);
        $sent = 0;

        $ratio = $this->settings->alertCacheHitRatioBelow();

        if ($ratio !== null) {
            foreach ($totals[RuntimeTypeEnum::Cache->value] ?? [] as $store => $total) {
                $hits = (int) round($total['hits']);
                $lookups = $hits + (int) round($total['misses']);
                $percent = $lookups > 0 ? (int) floor($hits * 100 / $lookups) : 100;

                if ($lookups >= self::MIN_CACHE_LOOKUPS && $percent < $ratio) {
                    $sent += $this->send($project, AlertEventEnum::CacheHitRatioLow, "cache:{$store}", "cache store {$store}: hit ratio {$percent}% in the last hour", ['store' => $store, 'hitRatio' => $percent, 'lookups' => $lookups]);
                }
            }
        }

        if ($this->settings->shouldAlertDeliveryFailures()) {
            foreach ([RuntimeTypeEnum::Mail->value, RuntimeTypeEnum::Notification->value] as $type) {
                foreach ($totals[$type] ?? [] as $name => $total) {
                    $failed = (int) round($total['errors']);

                    if ($failed > 0) {
                        $sent += $this->send($project, AlertEventEnum::DeliveryFailed, "{$type}:{$name}", "{$type} {$name}: {$failed} failed in the last hour", ['type' => $type, 'name' => $name, 'failed' => $failed]);
                    }
                }
            }
        }

        $spike = $this->settings->alertLogSpikePerHour();

        if ($spike !== null) {
            foreach ($totals[RuntimeTypeEnum::LogLevel->value] ?? [] as $channel => $total) {
                $count = (int) round($total['count']);

                if ($count >= $spike) {
                    $sent += $this->send($project, AlertEventEnum::LogSpike, "log:{$channel}", "log channel {$channel}: {$count} error entries in the last hour", ['channel' => $channel, 'count' => $count]);
                }
            }
        }

        $sent += $this->billing($project, $totals[RuntimeTypeEnum::BillingWebhook->value] ?? []);

        foreach ([
            [RuntimeTypeEnum::Auth, $this->settings->alertAuthFailedLoginsPerHour(), AlertEventEnum::AuthFailedLoginSpike, 'auth', 'guard %s: %d failed logins in the last hour', 'guard', 'failedLogins'],
            [RuntimeTypeEnum::Scout, $this->settings->alertScoutIndexFailuresPerHour(), AlertEventEnum::ScoutIndexFailures, 'scout', '%s: %d failed Scout index jobs in the last hour', 'model', 'failedJobs'],
        ] as [$type, $threshold, $event, $prefix, $summary, $nameKey, $countKey]) {
            if ($threshold === null) {
                continue;
            }

            // Failed-login rule (#180): per auth guard, lockouts not counted (they show on the card).
            // Scout rule (#184): failed `index` and `remove` jobs per searchable model, across engines.
            foreach ($totals[$type->value] ?? [] as $name => $total) {
                $failed = (int) round($total['errors']);

                if ($failed >= $threshold) {
                    $sent += $this->send($project, $event, "{$prefix}:{$name}", sprintf($summary, $name, $failed), [$nameKey => (string) $name, $countKey => $failed]);
                }
            }
        }

        return $sent;
    }

    /**
     * The last hour's estimated totals (`value / sample_rate`) per type and series name. Rows are
     * read in ID pages and folded at once, so only one total per series stays in memory.
     *
     * @return array<string, array<string, array{count: float, errors: float, hits: float, misses: float, payments: float}>>
     */
    private function totals(Project $project): array
    {
        $totals = [];

        RuntimeAggregate::query()
            ->where('project_id', $project->id)
            ->whereIn('type', array_keys(self::SERIES_DIMENSIONS))
            ->where('bucket', '>=', Date::now()->subHour())
            ->select(['id', 'type', 'sample_rate', 'dimensions', 'count', 'error_count', 'metrics'])
            ->lazyById(self::ROW_PAGE_SIZE)
            ->each(function (RuntimeAggregate $aggregate) use (&$totals): void {
                $type = $aggregate->type->value;

                if ($type === RuntimeTypeEnum::LogLevel->value && ! in_array($aggregate->dimensions['level'] ?? null, self::ERROR_LOG_LEVELS, true)) {
                    return;
                }

                $dimension = self::SERIES_DIMENSIONS[$type] ?? '';
                $name = (string) ($aggregate->dimensions[$dimension] ?? ($type === RuntimeTypeEnum::LogLevel->value ? 'default' : ''));
                $rate = max($aggregate->sample_rate, 0.0001);
                $total = $totals[$type][$name] ?? ['count' => 0.0, 'errors' => 0.0, 'hits' => 0.0, 'misses' => 0.0, 'payments' => 0.0];
                $totals[$type][$name] = [
                    'count' => $total['count'] + $aggregate->count / $rate,
                    'errors' => $total['errors'] + $aggregate->error_count / $rate,
                    'hits' => $total['hits'] + (float) ($aggregate->metrics['hits'] ?? 0) / $rate,
                    'misses' => $total['misses'] + (float) ($aggregate->metrics['misses'] ?? 0) / $rate,
                    'payments' => $total['payments'] + (float) ($aggregate->metrics['paymentFailedCount'] ?? 0) / $rate,
                ];
            });

        return $totals;
    }

    /**
     * The billing webhook rules (#178), per provider over the last hour.
     *
     * @param  array<string, array{count: float, errors: float, hits: float, misses: float, payments: float}>  $providers
     */
    private function billing(Project $project, array $providers): int
    {
        $threshold = $this->settings->alertBillingWebhookFailuresPerHour();
        $shouldAlertPayments = $this->settings->shouldAlertBillingPaymentFailures();
        $sent = 0;

        foreach ($providers as $provider => $total) {
            $failed = (int) round($total['errors']);
            $payments = (int) round($total['payments']);

            if ($threshold !== null && $failed >= $threshold) {
                $sent += $this->send($project, AlertEventEnum::BillingWebhookFailures, "billing-webhooks:{$provider}", "{$provider} webhooks: {$failed} failed in the last hour", ['provider' => $provider, 'failed' => $failed]);
            }

            if ($shouldAlertPayments && $payments > 0) {
                $sent += $this->send($project, AlertEventEnum::BillingPaymentFailed, "billing-payments:{$provider}", "{$provider}: {$payments} failed payments in the last hour", ['provider' => $provider, 'failedPayments' => $payments]);
            }
        }

        return $sent;
    }

    /**
     * Dispatches the alert unless the same subject alerted in the last hour.
     *
     * @param  array<string, mixed>  $data
     */
    private function send(Project $project, AlertEventEnum $event, string $subject, string $summary, array $data): int
    {
        // As AlertDispatcherService stores it: a subject longer than the column still cools down.
        $subject = mb_substr($subject, 0, AlertLog::SUBJECT_LENGTH);
        $isCoolingDown = AlertLog::query()
            ->where('project_id', $project->id)
            ->where('event', $event->value)
            ->where('subject', $subject)
            ->where('created_at', '>', Date::now()->subHour())
            ->exists();

        if ($isCoolingDown) {
            return 0;
        }

        $this->alerts->dispatch($event, $project, $summary, $data, subject: $subject);

        return 1;
    }
}
