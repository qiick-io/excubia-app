<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertEventEnum;
use App\Enums\RuntimeTypeEnum;
use App\Models\AlertLog;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use Illuminate\Database\Query\Expression;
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

    /** The sample rate as SQL, floored as the estimate in PHP was. */
    private const SAMPLE_RATE = 'case when sample_rate < 0.0001 then 0.0001 else sample_rate end';

    /** The series names one keyset page of a type holds. */
    public const SERIES_PAGE_SIZE = 500;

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
        $sent = 0;

        // Every series is judged: the rules run on each keyset page of one type's series.
        foreach ($this->seriesPages($project) as $totals) {
            $sent += $this->evaluatePage($project, $totals);
        }

        return $sent;
    }

    /**
     * The rules over one page of series totals.
     *
     * @param  array<string, array<string, array{count: float, errors: float, hits: float, misses: float, payments: float}>>  $totals
     */
    private function evaluatePage(Project $project, array $totals): int
    {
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
     * The last hour's estimated totals (`value / sample_rate`) per type and series name, summed
     * in SQL and read in keyset pages of series names: one grouped row per series leaves the
     * database, a page holds at most SERIES_PAGE_SIZE of them, and no series is left out.
     *
     * @return iterable<array<string, array<string, array{count: float, errors: float, hits: float, misses: float, payments: float}>>>
     */
    private function seriesPages(Project $project): iterable
    {
        $driver = (new RuntimeAggregate)->getConnection()->getDriverName();
        $rate = self::SAMPLE_RATE;

        foreach (self::SERIES_DIMENSIONS as $type => $dimension) {
            $default = $type === RuntimeTypeEnum::LogLevel->value ? 'default' : '';
            $name = 'coalesce('.$this->jsonText($driver, 'dimensions', $dimension).", '{$default}')";
            $after = null;

            do {
                $rows = RuntimeAggregate::query()->toBase()
                    ->where('project_id', $project->id)
                    ->where('type', $type)
                    ->where('bucket', '>=', Date::now()->subHour())
                    ->when($type === RuntimeTypeEnum::LogLevel->value, fn ($levels) => $levels
                        ->whereIn(new Expression($this->jsonText($driver, 'dimensions', 'level')), self::ERROR_LOG_LEVELS))
                    ->when($after !== null, fn ($page) => $page->where(new Expression($name), '>', $after))
                    ->select([
                        new Expression("{$name} as series_name"),
                        new Expression("sum(1.0 * count / {$rate}) as count_total"),
                        new Expression("sum(1.0 * error_count / {$rate}) as error_total"),
                        new Expression("{$this->metricSum($driver, 'hits')} as hit_total"),
                        new Expression("{$this->metricSum($driver, 'misses')} as miss_total"),
                        new Expression("{$this->metricSum($driver, 'paymentFailedCount')} as payment_total"),
                    ])
                    ->groupBy(new Expression($name))
                    ->orderBy('series_name')
                    ->limit(self::SERIES_PAGE_SIZE)
                    ->get();
                $page = [];

                foreach ($rows as $row) {
                    $after = (string) $row->series_name;
                    $page[$after] = [
                        'count' => (float) $row->count_total,
                        'errors' => (float) $row->error_total,
                        'hits' => (float) $row->hit_total,
                        'misses' => (float) $row->miss_total,
                        'payments' => (float) $row->payment_total,
                    ];
                }

                if ($page !== []) {
                    yield [$type => $page];
                }
            } while ($rows->count() === self::SERIES_PAGE_SIZE);
        }
    }

    /**
     * The estimated sum of a numeric metric over the grouped rows.
     *
     * @param  literal-string  $key
     * @return literal-string
     */
    private function metricSum(string $driver, string $key): string
    {
        return 'sum(cast(coalesce('.$this->jsonText($driver, 'metrics', $key).", '0') as decimal(20, 4)) / ".self::SAMPLE_RATE.')';
    }

    /**
     * Text inside a JSON column as SQL, as ProjectRuntimeService reads it; missing is NULL.
     *
     * @param  'dimensions'|'metrics'  $column
     * @param  literal-string  $key
     * @return literal-string
     */
    private function jsonText(string $driver, string $column, string $key): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "json_unquote(json_extract({$column}, '$.\"{$key}\"'))",
            'pgsql' => "({$column}->>'{$key}')",
            default => "json_extract({$column}, '$.\"{$key}\"')",
        };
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
