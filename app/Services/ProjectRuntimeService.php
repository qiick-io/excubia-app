<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\RuntimeRoutesQueryData;
use App\Data\TimeRangeData;
use App\Enums\RuntimeTypeEnum;
use App\Enums\TimeRangeEnum;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;

/**
 * The runtime of a project over a time range (#24, #107, #113), from the aggregates excubia-core
 * pushes: one card per runtime type. Counts are estimated real counts (`count / sample_rate`);
 * `isSampled` tells the page to show them as approximate. Durations, memory and repeats are the
 * recorded ones; p50, p95 and p99 come from the optional latency histograms (core
 * `$defs.histogram`).
 *
 * SQL sums each series (type, dimensions with release, sample rate) over the window, histogram
 * buckets and summed metrics included, so PHP only folds series that differ by release or sample
 * rate. The charts are summed per bucket of the range in SQL (TimeSeriesService). Server gauges
 * are readings: the card shows each server's latest sample. The deploys of the range (#106) come
 * along for the chart markers.
 *
 * @phpstan-type Series array{type: string, sampleRate: float, dimensions: array<string, string>, count: int, errorCount: int, totalMs: float|null, maxMs: float|null, lastAt: CarbonImmutable, histogram: list<float>|null, metrics: array<string, float|null>, estimated: array<string, float>, tableCount: int}
 */
class ProjectRuntimeService
{
    /** Rows per table, so the page stays light. */
    public const TABLE_LIMIT = 20;

    private const int SERIES_BATCH_SIZE = 200;

    /** Upper bounds (inclusive, ms) of histogram buckets 0 to 10; bucket 11 is the overflow. */
    private const HISTOGRAM_BOUNDS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    private const CACHE_NOT_COLLECTED_HINT = "No cache events in this range. Either the app did not use its cache, or the cache type is off: it is off by default in excubia-core, so set runtime.cache.enabled to true in the project's excubia.json to collect the hits and misses of every cache store, the database store included.";

    /** Log levels of core's `logLevel`, most severe first. */
    private const LOG_LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'unknown'];

    /** Histogram bucket indexes (RuntimeTypeEnum::HISTOGRAM_LENGTH of them). */
    private const HISTOGRAM_INDEXES = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];

    /**
     * The summed and maxed metrics of RuntimeTypeEnum::metrics(), server gauges aside (they are
     * readings, see servers()), read in SQL. A test keeps the two lists in step.
     */
    public const SQL_METRICS = [
        'totalMb' => 'sum', 'maxMb' => 'max', 'hits' => 'sum', 'misses' => 'sum', 'writes' => 'sum', 'deletes' => 'sum', 'totalRepeats' => 'sum', 'maxRepeats' => 'max',
        // `ai` (#129), read only by AiUsageService.
        'failoverCount' => 'sum', 'inputTokens' => 'sum', 'outputTokens' => 'sum', 'cacheReadInputTokens' => 'sum', 'cacheWriteInputTokens' => 'sum',
        'reasoningTokens' => 'sum', 'imageInputTokens' => 'sum', 'imageOutputTokens' => 'sum', 'audioSeconds' => 'sum', 'searchUnits' => 'sum',
        // `octane` (#168); its `maxMb` is the one above.
        'workerStarts' => 'sum', 'workerStops' => 'sum', 'requests' => 'sum', 'tasks' => 'sum', 'ticks' => 'sum', 'totalRequestsAtStop' => 'sum', 'maxRequestsAtStop' => 'max', 'maxGrowthMb' => 'max',
        // `reverb` (#175).
        'connectionsOpened' => 'sum', 'connectionsRejected' => 'sum', 'connectionsPruned' => 'sum', 'messagesReceived' => 'sum', 'messagesSent' => 'sum',
        'publicChannelsCreated' => 'sum', 'privateChannelsCreated' => 'sum', 'presenceChannelsCreated' => 'sum',
        'publicChannelsRemoved' => 'sum', 'privateChannelsRemoved' => 'sum', 'presenceChannelsRemoved' => 'sum', 'maxConnections' => 'max',
        // `billingWebhook` (#178).
        'handledCount' => 'sum', 'paymentFailedCount' => 'sum', 'paymentActionRequiredCount' => 'sum', 'subscriptionCanceledCount' => 'sum',
        // `auth` (#180).
        'loginCount' => 'sum', 'lockoutCount' => 'sum', 'tokenAuthenticationCount' => 'sum',
        // `scout` (#184).
        'modelCount' => 'sum',
        // `pennant` (#189).
        'activeCount' => 'sum', 'inactiveCount' => 'sum', 'resolvedCount' => 'sum', 'unknownCount' => 'sum',
    ];

    /**
     * Growth of a worker's memory since its first request (MiB) above which the Octane card
     * flags a possible leak (#168).
     *
     * ponytail: one fixed threshold for every app; make it a setting if apps with large
     * per-request caches see false alarms.
     */
    public const OCTANE_LEAK_GROWTH_MB = 32;

    /** The check whose `details` carry `octane.server` and `octane.max_requests` (core #213). */
    private const OCTANE_CONFIG_CHECK = 'laravel-octane-config';

    /** The check whose `details` carry the Reverb server's `isReachable` and `latencyMs` (core #215). */
    private const REVERB_CHECK = 'laravel-reverb';

    /** Channel prefixes of the `reverb` counters (`publicChannelsCreated` …). */
    private const REVERB_CHANNEL_PREFIXES = ['public', 'private', 'presence'];

    /** The types of the Runtime tab; the AI usage types (#129) have their own tab (AiUsageService). */
    private const AI_TYPES = [RuntimeTypeEnum::Ai, RuntimeTypeEnum::AiTool];

    /** Runtime types exposed by the assistant's tables. */
    private const ASSISTANT_TYPES = [
        RuntimeTypeEnum::Request, RuntimeTypeEnum::SlowQuery, RuntimeTypeEnum::Job, RuntimeTypeEnum::ScheduledTask,
        RuntimeTypeEnum::OutgoingHttp, RuntimeTypeEnum::QueueWait, RuntimeTypeEnum::Command, RuntimeTypeEnum::Cache,
        RuntimeTypeEnum::Mail, RuntimeTypeEnum::Notification,
    ];

    /** The levels the error-log chart counts. */
    private const ERROR_LOG_LEVELS = ['emergency', 'alert', 'critical', 'error'];

    /** Display keys, excluding release and other dimensions that a table folds together. */
    private const DIMENSION_ALIASES = ['dimension_0', 'dimension_1', 'dimension_2', 'dimension_3'];

    private const TABLE_DIMENSIONS = [
        'request' => ['route', 'method'], 'slowQuery' => ['sql', 'connection'], 'job' => ['job', 'queue'],
        'scheduledTask' => ['task'], 'outgoingHttp' => ['host'], 'queueWait' => ['job', 'queue'],
        'command' => ['command'], 'cache' => ['store', 'keyPrefix'], 'mail' => ['mailable', 'mailer'],
        'notification' => ['notification', 'channel'], 'requestMemory' => ['route', 'method'],
        'jobMemory' => ['job', 'queue'], 'logLevel' => ['level', 'channel'],
        'deprecation' => ['source', 'message', 'phpVersion'], 'duplicateQuery' => ['origin', 'name', 'sql', 'connection'],
        'octane' => ['server', 'octaneServer', 'workerType'], 'reverb' => ['server', 'appId'],
        'billingWebhook' => ['provider', 'eventType'], 'auth' => ['guard'], 'scout' => ['model', 'engine', 'operation'], 'pennant' => ['feature'],
    ];

    /** A `pennant` feature core hashed: the first 12 hex characters of the name's sha256 (core #226). */
    private const PENNANT_HASHED_FEATURE = '/^[0-9a-f]{12}$/';

    public function __construct(
        private readonly TimeSeriesService $timeSeries,
        private readonly SettingsRepositoryService $settings,
    ) {}

    /**
     * @return array<string, mixed>|null null when the project never pushed runtime data
     */
    public function summary(Project $project, ?TimeRangeData $range = null, ?RuntimeRoutesQueryData $routeFilters = null): ?array
    {
        if (! $this->hasRuntime($project)) {
            return null;
        }

        $now = CarbonImmutable::instance(Date::now());
        $range ??= TimeRangeData::fromPreset(TimeRangeEnum::DEFAULT, $now);
        [$byType, $tableCounts] = $this->tableSeries($project, $range, array_keys(self::TABLE_DIMENSIONS), $routeFilters);
        $of = fn (RuntimeTypeEnum $type): Collection => $byType->get($type->value, collect());
        $tables = $this->runtimeTables($project, $range, $byType, $routeFilters);
        [$servers, $tableCounts['server']] = $this->servers($project, $range);

        return [
            'range' => $range->value(),
            'hours' => intdiv($range->seconds(), 3600),
            'isSampled' => $this->hasSampledRuntime($project, $range),
            'tableCounts' => $tableCounts,
            'skippedAggregates' => $project->skipped_runtime_aggregates,
            ...$tables,
            'requests' => [...$tables['requests'], 'timeline' => $this->requestTimeline($project, $range)],
            'jobTimeline' => $this->jobTimeline($project, $range),
            'requestMemory' => $this->memoryTable($of(RuntimeTypeEnum::RequestMemory), ['route', 'method']),
            'jobMemory' => $this->memoryTable($of(RuntimeTypeEnum::JobMemory), ['job', 'queue']),
            'logLevels' => $this->logLevels($project, $of(RuntimeTypeEnum::LogLevel), $range),
            'deprecations' => $this->countTable($of(RuntimeTypeEnum::Deprecation), ['source', 'message', 'phpVersion']),
            'duplicateQueries' => $this->duplicateQueries($of(RuntimeTypeEnum::DuplicateQuery)),
            'servers' => $servers,
            'octane' => $this->octane($project, $of(RuntimeTypeEnum::Octane)),
            'reverb' => $this->reverb($project, $of(RuntimeTypeEnum::Reverb)),
            'billing' => $this->billing($of(RuntimeTypeEnum::BillingWebhook), $this->wholeRangeSeries($project, $range, RuntimeTypeEnum::BillingWebhook)),
            'auth' => $this->auth($of(RuntimeTypeEnum::Auth)),
            'scout' => $this->scout($of(RuntimeTypeEnum::Scout)),
            'pennant' => $this->pennant($project, $of(RuntimeTypeEnum::Pennant), $now),
            'deploys' => $this->timeSeries->deploys($project, $range),
        ];
    }

    /**
     * Overview uses request totals, top routes and the job activity chart.
     *
     * @return array<string, mixed>|null
     */
    public function overview(Project $project, TimeRangeData $range): ?array
    {
        if (! $this->hasRuntime($project)) {
            return null;
        }

        [$requests, $total] = $this->boundedSeries($project, $range, RuntimeTypeEnum::Request, self::TABLE_DIMENSIONS['request']);

        return [
            'range' => $range->value(),
            'hours' => intdiv($range->seconds(), 3600),
            'isSampled' => $this->hasSampledRuntime($project, $range),
            'requests' => $this->requestTotals($project, $range, $requests, total: $total),
            'jobTimeline' => $this->jobTimeline($project, $range),
        ];
    }

    /**
     * Computes the assistant's runtime tables with only the required SQL metric projections.
     *
     * @return array<string, mixed>|null
     */
    public function assistantSummary(Project $project, TimeRangeData $range): ?array
    {
        $summaryTypes = array_column(self::ASSISTANT_TYPES, 'value');
        // One summary of the finite type set avoids querying each empty table. The minimum
        // sample rate also tells us if a selected table was sampled below its display cap.
        $observed = $this->window($project, null, $range->from, $range->until)
            ->whereIn('type', $summaryTypes)->selectRaw('type, min(sample_rate) as minimum_rate')
            ->groupBy('type')->pluck('minimum_rate', 'type');

        if ($observed->isEmpty() && ! $this->hasRuntime($project)) {
            return null;
        }

        $presentTypes = array_values(array_intersect($summaryTypes, $observed->keys()->all()));
        [$byType, $tableCounts] = $this->tableSeries($project, $range, $presentTypes);
        $otherTypes = array_values(array_diff(array_column(RuntimeTypeEnum::cases(), 'value'), [...$summaryTypes, ...array_column(self::AI_TYPES, 'value')]));

        return [
            'range' => $range->value(),
            'isSampled' => $observed->contains(fn (mixed $rate): bool => (float) $rate < 1)
                || $this->window($project, null, $range->from, $range->until)->where('sample_rate', '<', 1)->whereIn('type', $otherTypes)->exists(),
            'tableCounts' => $tableCounts + array_fill_keys($summaryTypes, 0),
            ...$this->runtimeTables($project, $range, $byType, availableTypes: $presentTypes),
        ];
    }

    private function hasRuntime(Project $project): bool
    {
        return $project->skipped_runtime_aggregates !== 0 || $project->runtimeAggregates()->exists();
    }

    /** Sampling describes the whole range, including rows outside the displayed tables. */
    private function hasSampledRuntime(Project $project, TimeRangeData $range): bool
    {
        return $this->window($project, null, $range->from, $range->until)
            ->where('sample_rate', '<', 1)->whereNotIn('type', array_column(self::AI_TYPES, 'value'))->exists();
    }

    /**
     * @param  Collection<string, Collection<int, Series>>  $byType
     * @param  list<string>|null  $availableTypes
     * @return array{requests: array<string, mixed>, slowQueries: array<mixed>, jobs: array<mixed>, scheduledTasks: array<mixed>, outgoingHttp: array<mixed>, queueWait: array<mixed>, commands: array<mixed>, cache: array<mixed>, mail: array<mixed>, notifications: array<mixed>}
     */
    private function runtimeTables(Project $project, TimeRangeData $range, Collection $byType, ?RuntimeRoutesQueryData $routeFilters = null, ?array $availableTypes = null): array
    {
        $of = fn (RuntimeTypeEnum $type): Collection => $byType->get($type->value, collect());

        $hasType = fn (RuntimeTypeEnum $type): bool => $availableTypes === null || in_array($type->value, $availableTypes, true);

        return [
            'requests' => $this->requestTotals($project, $range, $of(RuntimeTypeEnum::Request), $routeFilters, hasRequests: $hasType(RuntimeTypeEnum::Request)),
            'slowQueries' => $this->timedTable($of(RuntimeTypeEnum::SlowQuery), ['sql', 'connection']),
            'jobs' => $this->timedTable($of(RuntimeTypeEnum::Job), ['job', 'queue']),
            'scheduledTasks' => $this->timedTable($of(RuntimeTypeEnum::ScheduledTask), ['task']),
            'outgoingHttp' => $this->timedTable($of(RuntimeTypeEnum::OutgoingHttp), ['host']),
            'queueWait' => $this->timedTable($of(RuntimeTypeEnum::QueueWait), ['job', 'queue']),
            'commands' => $this->timedTable($of(RuntimeTypeEnum::Command), ['command']),
            'cache' => $this->cache($of(RuntimeTypeEnum::Cache), $hasType(RuntimeTypeEnum::Cache) ? $this->wholeRangeSeries($project, $range, RuntimeTypeEnum::Cache) : collect()),
            'mail' => $this->countTable($of(RuntimeTypeEnum::Mail), ['mailable', 'mailer']),
            'notifications' => $this->countTable($of(RuntimeTypeEnum::Notification), ['notification', 'channel']),
        ];
    }

    /**
     * @param  Collection<int, Series>  $requests
     * @return array<string, mixed>
     */
    private function requestTotals(Project $project, TimeRangeData $range, Collection $requests, ?RuntimeRoutesQueryData $routeFilters = null, ?int $total = null, bool $hasRequests = true): array
    {
        return [
            ...$this->totals($hasRequests ? $this->wholeRangeSeries($project, $range, RuntimeTypeEnum::Request) : collect()),
            ...($total === null ? [] : ['routesTotal' => $total]),
            'routes' => $this->timedTable($requests, ['route', 'method'], $routeFilters),
        ];
    }

    /** @return list<array<string, int|string>> */
    private function jobTimeline(Project $project, TimeRangeData $range): array
    {
        // Processed vs failed per bucket (#250). Released attempts are absent from core's payload.
        $outcome = $this->jsonText($this->driver(), 'dimensions', 'outcome');

        return $this->timeSeries->points($this->window($project, RuntimeTypeEnum::Job, $range->from, $range->until), 'bucket', [
            'processed' => "case when {$outcome} = 'failed' then 0 else 1.0 * count / sample_rate end",
            'failed' => "case when {$outcome} = 'failed' then 1.0 * count / sample_rate else 0 end",
        ], $range);
    }

    /**
     * The project's aggregates of one type (or all) from the start of the window, up to `$through`
     * (included) when the window ends before now (#247), as a base query.
     */
    private function window(Project $project, ?RuntimeTypeEnum $type, CarbonImmutable $from, ?CarbonImmutable $through = null): Builder
    {
        return RuntimeAggregate::query()
            ->where('project_id', $project->id)
            ->when($type !== null, fn ($query) => $query->where('type', $type?->value))
            ->where('bucket', '>=', $from)
            ->when($through !== null, fn ($query) => $query->where('bucket', '<=', $through))
            ->toBase();
    }

    /**
     * Estimated events and errors per bucket of the range, from the given query of minutes.
     *
     * @return list<array{at: string, count: int, errors: int}>
     */
    private function timeline(Builder $query, TimeRangeData $range): array
    {
        /** @var list<array{at: string, count: int, errors: int}> */
        return $this->timeSeries->points($query, 'bucket', ['count' => '1.0 * count / sample_rate', 'errors' => '1.0 * error_count / sample_rate'], $range);
    }

    /**
     * Requests per bucket of the range (#251, #246): estimated 1/2/3xx, 4xx and 5xx counts from
     * each series' `statusClass`, and the average and p95 duration of the bucket. The average is
     * the recorded total over the recorded count (sampling cancels out); p95 comes from the
     * bucket's summed histograms like percentiles(), capped at the bucket's slowest request.
     * A bucket without requests has null durations, so the chart draws a gap, not a zero.
     *
     * @return list<array{at: string, ok: int, clientErrors: int, serverErrors: int, averageMs: float|null, p95Ms: float|null}>
     */
    private function requestTimeline(Project $project, TimeRangeData $range): array
    {
        $query = $this->window($project, RuntimeTypeEnum::Request, $range->from, $range->until);
        $statusClass = $this->jsonText($this->driver(), 'dimensions', 'statusClass');
        $sums = [
            'count' => '1.0 * count / sample_rate',
            'clientErrors' => "case when {$statusClass} = '4xx' then 1.0 * count / sample_rate else 0 end",
            'serverErrors' => "case when {$statusClass} = '5xx' then 1.0 * count / sample_rate else 0 end",
            'recordedCount' => 'count',
            'recordedMs' => 'coalesce(total_ms, 0)',
        ];

        foreach (self::HISTOGRAM_INDEXES as $i) {
            $sums['histogram'.$i] = 'coalesce('.$this->jsonNumber($this->driver(), 'histogram', $i).', 0) * 1000 / sample_rate';
        }

        $points = $this->timeSeries->points($query, 'bucket', $sums, $range, maxes: ['maxMs' => 'max_ms']);

        return array_map(function (array $point): array {
            $recordedCount = (int) $point['recordedCount'];
            // Histogram counts were scaled by 1000 before rounding, so sampled fractions survive.
            $histogram = array_map(fn (int $i): float => (int) $point['histogram'.$i] / 1000, self::HISTOGRAM_INDEXES);

            return [
                'at' => (string) $point['at'],
                'ok' => max(0, (int) $point['count'] - (int) $point['clientErrors'] - (int) $point['serverErrors']),
                'clientErrors' => (int) $point['clientErrors'],
                'serverErrors' => (int) $point['serverErrors'],
                'averageMs' => $recordedCount > 0 ? round((int) $point['recordedMs'] / $recordedCount, 1) : null,
                'p95Ms' => $recordedCount > 0 ? $this->histogramPercentiles($histogram, (float) $point['maxMs'])['p95'] : null,
            ];
        }, $points);
    }

    /** The database driver of the runtime tables, for the JSON expressions. */
    private function driver(): string
    {
        return (new RuntimeAggregate)->getConnection()->getDriverName();
    }

    /**
     * Text inside a JSON column as SQL (a dimension such as `statusClass`); missing is NULL.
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
     * @param  list<string>  $types
     * @return array{Collection<string, Collection<int, Series>>, array<string, int>}
     */
    private function tableSeries(Project $project, TimeRangeData $range, array $types, ?RuntimeRoutesQueryData $routeFilters = null): array
    {
        $series = [];
        $counts = [];

        foreach ($types as $value) {
            $type = RuntimeTypeEnum::from($value);
            [$series[$value], $counts[$value]] = $this->boundedSeries($project, $range, $type, self::TABLE_DIMENSIONS[$value],
                $type === RuntimeTypeEnum::Request ? $routeFilters : null);
        }

        return [collect($series), $counts];
    }

    /**
     * Rank display groups before fetching any histogram or metrics payload. The SQL aggregates
     * fold releases and sample rates while retaining both estimated and recorded values.
     *
     * @param  list<literal-string>  $dimensions
     * @return array{Collection<int, Series>, int}
     */
    private function boundedSeries(Project $project, TimeRangeData $range, RuntimeTypeEnum $type, array $dimensions, ?RuntimeRoutesQueryData $filters = null): array
    {
        $driver = $this->driver();
        $base = $this->window($project, $type, $range->from, $range->until);

        if ($filters !== null && $filters->search !== '') {
            $method = $this->jsonText($driver, 'dimensions', 'method');
            $route = $this->jsonText($driver, 'dimensions', 'route');
            $searchText = in_array($driver, ['mysql', 'mariadb'], true)
                ? "concat(coalesce({$method}, ''), ' ', coalesce({$route}, ''))"
                : "coalesce({$method}, '') || ' ' || coalesce({$route}, '')";
            $pattern = '%'.strtr(mb_strtolower($filters->search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $base->whereRaw("lower({$searchText}) like ? escape '!'", [$pattern]);
        }

        $ranked = clone $base;
        $expressions = [];

        foreach ($dimensions as $index => $dimension) {
            $expression = 'coalesce('.$this->jsonText($driver, 'dimensions', $dimension).", '')";
            $alias = self::DIMENSION_ALIASES[$index];
            $expressions[$alias] = $expression;
            $ranked->selectRaw("{$expression} as {$alias}")->groupByRaw($expression);
        }

        if ($filters?->isErrorsOnly === true) {
            $ranked->havingRaw('round(sum(1.0 * error_count / sample_rate), 0) > 0');
        }

        $ranked->selectRaw('count(*) over () as table_count');

        // PostgreSQL only accepts numeric for round with a precision argument.
        $roundDuration = $driver === 'pgsql' ? 'round(cast(%s as numeric), 1)' : 'round(%s, 1)';
        $sort = match ($type) {
            RuntimeTypeEnum::Octane => 'sum(1.0 * '.$this->jsonNumber($driver, 'metrics', 'requests').' / sample_rate)',
            RuntimeTypeEnum::Reverb => 'sum(1.0 * '.$this->jsonNumber($driver, 'metrics', 'messagesSent').' / sample_rate)',
            default => match ($filters?->sortColumn) {
                'errors' => 'round(sum(1.0 * error_count / sample_rate), 0)',
                'averageMs' => sprintf($roundDuration, 'sum(total_ms) / nullif(sum(count), 0)'),
                'maxMs' => sprintf($roundDuration, 'max(max_ms)'),
                default => 'round(sum(1.0 * count / sample_rate), 0)',
            },
        };
        $direction = $filters?->isDescending === false ? 'asc' : 'desc';
        // All databases use the same null ordering as the table comparator.
        $ranked->orderByRaw("case when {$sort} is null then 0 else 1 end {$direction}")->orderByRaw("{$sort} {$direction}");

        foreach ($expressions as $alias => $expression) {
            $ranked->orderBy($alias);
        }

        $base->joinSub($ranked->limit(self::TABLE_LIMIT), 'top_dimensions', function ($join) use ($expressions): void {
            foreach ($expressions as $alias => $expression) {
                $join->whereRaw("{$expression} = top_dimensions.{$alias}");
            }
        });

        if (in_array($type, [RuntimeTypeEnum::Job, RuntimeTypeEnum::ScheduledTask], true)) {
            $outcome = $this->jsonText($driver, 'dimensions', 'outcome');
            // Unknown sender-defined outcomes share a bucket to keep the selected groups bounded.
            $expressions['outcome'] = "case when {$outcome} is null or {$outcome} = '' then '' when {$outcome} in ('processed', 'failed', 'released', 'finished', 'skipped', 'started') then {$outcome} else 'other' end";
        }

        $rows = $this->rollups($base, $type, $expressions, [...$dimensions, ...array_intersect(['outcome'], array_keys($expressions))], hasTableCount: true);

        return [$rows, $rows->first()['tableCount'] ?? 0];
    }

    /** @return Collection<int, Series> */
    private function wholeRangeSeries(Project $project, TimeRangeData $range, RuntimeTypeEnum $type): Collection
    {
        return $this->rollups($this->window($project, $type, $range->from, $range->until)->havingRaw('count(*) > 0'), $type, [], []);
    }

    /**
     * @param  array<literal-string, literal-string>  $expressions
     * @param  list<string>  $dimensions
     * @return Collection<int, Series>
     */
    private function rollups(Builder $query, RuntimeTypeEnum $type, array $expressions, array $dimensions, bool $hasTableCount = false): Collection
    {
        $driver = $this->driver();
        $query->selectRaw('0 as id, ? as type, 1 as sample_rate, sum(count) as count, sum(error_count) as error_count, sum(total_ms) as total_ms, max(max_ms) as max_ms, max(bucket) as last_at, count(histogram) as histogram_rows', [$type->value])
            ->selectRaw('sum(1.0 * count / sample_rate) as estimated_count, sum(1.0 * error_count / sample_rate) as estimated_errors');

        if ($hasTableCount) {
            $query->selectRaw('max(top_dimensions.table_count) as table_count');
        }

        foreach ($expressions as $alias => $expression) {
            $query->selectRaw("{$expression} as {$alias}")->groupByRaw($expression);
        }

        foreach (self::HISTOGRAM_INDEXES as $index) {
            $number = $this->jsonNumber($driver, 'histogram', $index);
            $query->selectRaw("sum(1.0 * {$number} / sample_rate) as histogram_{$index}");
        }

        $metrics = array_intersect_key(self::SQL_METRICS, $type->metrics());

        foreach ($metrics as $metric => $aggregate) {
            $number = $this->jsonNumber($driver, 'metrics', $metric);
            $alias = strtolower($metric);
            $query->selectRaw("{$aggregate}({$number}) as metric_{$alias}")
                ->selectRaw("{$aggregate}(1.0 * {$number} / sample_rate) as estimated_{$alias}");
        }

        return $query->get()->map(fn (object $row): array => $this->estimatedSeries((array) $row, array_keys($expressions), $dimensions, array_keys($metrics)))->values();
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $aliases
     * @param  list<string>  $dimensions
     * @param  list<string>  $metrics
     * @return Series
     */
    private function estimatedSeries(array $values, array $aliases, array $dimensions, array $metrics): array
    {
        $keys = array_map(fn (string $alias): string => (string) $values[$alias], $aliases);
        $series = $this->toSeries($values, [0 => array_combine($dimensions, $keys)]);
        $series['estimated'] = ['count' => (float) $values['estimated_count'], 'errorCount' => (float) $values['estimated_errors']];

        foreach ($metrics as $metric) {
            $series['estimated'][$metric] = (float) $values['estimated_'.strtolower($metric)];
        }

        return $series;
    }

    /**
     * Every series of the given types in the window, summed in SQL: counts, durations, histogram
     * buckets and the summed or maxed metrics of those types (server gauges excluded, see
     * servers()). A JSON number is cast to decimal so MySQL and PostgreSQL add it like SQLite
     * does. A series' histogram sums only the minutes that have one, and is null when none has.
     * Metrics of other types are null. `$until` (excluded) ends the window before now, so the AI
     * tab can sum the minutes of each price period apart (#202).
     *
     * @param  array<int, RuntimeTypeEnum>  $types
     * @return LazyCollection<int, Series>
     */
    public function series(Project $project, CarbonImmutable $from, array $types, ?CarbonImmutable $until = null): LazyCollection
    {
        $query = $this->window($project, null, $from)
            ->whereIn('type', array_map(fn (RuntimeTypeEnum $type): string => $type->value, $types))
            ->when($until !== null, fn (Builder $query) => $query->where('bucket', '<', $until));
        $driver = (new RuntimeAggregate)->getConnection()->getDriverName();
        $metrics = array_intersect_key(self::SQL_METRICS, array_merge(...array_map(fn (RuntimeTypeEnum $type): array => $type->metrics(), $types)));
        $selects = ['min(id) as id', 'sum(count) as count', 'sum(error_count) as error_count', 'sum(total_ms) as total_ms', 'max(max_ms) as max_ms', 'max(bucket) as last_at', 'count(histogram) as histogram_rows'];

        foreach (self::HISTOGRAM_INDEXES as $i) {
            $selects[] = 'sum('.$this->jsonNumber($driver, 'histogram', $i).') as histogram_'.$i;
        }

        foreach ($metrics as $metric => $merge) {
            $selects[] = $merge.'('.$this->jsonNumber($driver, 'metrics', $metric).') as metric_'.$metric;
        }

        $grouped = $query->select(['type', 'dimension_key', 'sample_rate'])
            ->addSelect(array_map(fn (string $select): Expression => new Expression($select), $selects))
            ->groupBy('type', 'dimension_key', 'sample_rate');
        // The first row ID is unique to each group. Page the grouped result before joining its
        // dimensions so the database sends only one bounded batch at a time.
        $rows = $query->newQuery()->fromSub($grouped, 'runtime_series')
            ->join('runtime_aggregates', 'runtime_aggregates.id', '=', 'runtime_series.id')
            ->select(['runtime_series.*', 'runtime_aggregates.dimensions'])
            ->lazyById(self::SERIES_BATCH_SIZE, 'runtime_series.id', 'id');

        return $rows->map(function (object $row): array {
            $dimensions = json_decode((string) $row->dimensions, true, flags: JSON_THROW_ON_ERROR);

            return $this->toSeries((array) $row, [(int) $row->id => $dimensions]);
        });
    }

    /**
     * One row of the series query as a series, with its dimensions.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, string>>  $dimensions  by the series' first id
     * @return Series
     */
    private function toSeries(array $row, array $dimensions): array
    {
        // Lower case: PostgreSQL folds the unquoted metric aliases.
        $values = array_change_key_case($row);
        $histogram = null;

        if ((int) $values['histogram_rows'] > 0) {
            $histogram = [];

            foreach (self::HISTOGRAM_INDEXES as $i) {
                $histogram[] = (float) $values["histogram_{$i}"];
            }
        }

        $metrics = [];

        foreach (array_keys(self::SQL_METRICS) as $metric) {
            $value = $values['metric_'.strtolower($metric)] ?? null;
            $metrics[$metric] = $value === null ? null : (float) $value;
        }

        return [
            'type' => (string) $values['type'],
            'sampleRate' => (float) $values['sample_rate'],
            'dimensions' => $dimensions[(int) $values['id']] ?? [],
            'count' => (int) $values['count'],
            'errorCount' => (int) $values['error_count'],
            'totalMs' => $values['total_ms'] === null ? null : (float) $values['total_ms'],
            'maxMs' => $values['max_ms'] === null ? null : (float) $values['max_ms'],
            'lastAt' => CarbonImmutable::parse((string) $values['last_at'], 'UTC'),
            'histogram' => $histogram,
            'metrics' => $metrics,
            'estimated' => [],
            'tableCount' => (int) ($values['table_count'] ?? 0),
        ];
    }

    /**
     * A number inside a JSON column as SQL, cast to decimal so MySQL and PostgreSQL (which read
     * JSON values as text) add and compare it like SQLite does. Missing or JSON null is NULL.
     *
     * @param  'histogram'|'metrics'  $column
     * @param  literal-string|value-of<self::HISTOGRAM_INDEXES>  $key  a fixed metric name or a histogram index
     * @return literal-string
     */
    public function jsonNumber(string $driver, string $column, string|int $key): string
    {
        $value = match ($driver) {
            'mysql', 'mariadb' => is_int($key) ? "json_unquote(json_extract({$column}, '$[{$key}]'))" : "json_unquote(json_extract({$column}, '$.\"{$key}\"'))",
            'pgsql' => is_int($key) ? "({$column}->>{$key})" : "({$column}->>'{$key}')",
            default => is_int($key) ? "json_extract({$column}, '$[{$key}]')" : "json_extract({$column}, '$.\"{$key}\"')",
        };

        // MySQL and MariaDB unquote a JSON null to the string 'null'.
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $value = "nullif({$value}, 'null')";
        }

        return "cast({$value} as decimal(20, 4))";
    }

    /**
     * Estimated count and errors, average and slowest duration, and percentiles of the series.
     *
     * @param  Collection<int, Series>  $series
     * @return array{count: int, errors: int, averageMs: float|null, maxMs: float|null, p50: float|null, p95: float|null, p99: float|null}
     */
    private function totals(Collection $series): array
    {
        $recorded = $series->sum('count');

        return [
            'count' => $this->estimate($series, 'count'),
            'errors' => $this->estimate($series, 'errorCount'),
            // Null without any duration, as for a Scout search (#184).
            'averageMs' => $recorded > 0 && $series->contains(fn (array $one): bool => $one['totalMs'] !== null) ? round($series->sum('totalMs') / $recorded, 1) : null,
            'maxMs' => $series->max('maxMs') === null ? null : round((float) $series->max('maxMs'), 1),
            ...$this->percentiles($series->reject(fn (array $one): bool => ($one['dimensions']['outcome'] ?? '') === 'skipped')),
        ];
    }

    /**
     * p50, p95 and p99 by the recipe of core `$defs.histogram`: histograms summed element by
     * element (each divided by its sample rate), then linear interpolation inside the bucket that
     * holds the rank, never above the slowest duration. Series without a histogram are left out;
     * all null when none has one. Skipped scheduled tasks (0 ms) are left out by totals().
     *
     * @param  Collection<int, Series>  $series
     * @return array{p50: float|null, p95: float|null, p99: float|null}
     */
    public function percentiles(Collection $series): array
    {
        $withHistogram = $series->filter(fn (array $one): bool => $one['histogram'] !== null);
        $buckets = array_fill(0, RuntimeTypeEnum::HISTOGRAM_LENGTH, 0.0);

        foreach ($withHistogram as $one) {
            foreach ((array) $one['histogram'] as $i => $value) {
                $buckets[$i] += $value / $one['sampleRate'];
            }
        }

        return $this->histogramPercentiles($buckets, (float) $withHistogram->max('maxMs'));
    }

    /**
     * p50, p95 and p99 of summed histogram buckets (core `$defs.histogram`): linear interpolation
     * inside the bucket that holds the rank, never above `$max`, the slowest duration. All null
     * when the buckets are empty.
     *
     * @param  array<int, float>  $buckets  by HISTOGRAM_INDEXES
     * @return array{p50: float|null, p95: float|null, p99: float|null}
     */
    private function histogramPercentiles(array $buckets, float $max): array
    {
        $total = array_sum($buckets);
        $result = ['p50' => null, 'p95' => null, 'p99' => null];

        if ($total <= 0) {
            return $result;
        }

        foreach (['p50' => 0.5, 'p95' => 0.95, 'p99' => 0.99] as $key => $share) {
            $rank = $share * $total;
            $cumulative = 0.0;

            foreach ($buckets as $i => $value) {
                $previous = $cumulative;
                $cumulative += $value;

                if ($value <= 0 || $cumulative < $rank) {
                    continue;
                }

                $lower = $i === 0 ? 0 : (self::HISTOGRAM_BOUNDS[$i - 1] ?? 0);
                $upper = self::HISTOGRAM_BOUNDS[$i] ?? max($max, 10000);
                $result[$key] = round(min($lower + ($upper - $lower) * ($rank - $previous) / $value, $max), 1);

                break;
            }
        }

        return $result;
    }

    /** @param Collection<int, Series> $series */
    private function estimate(Collection $series, string $field): int
    {
        return (int) round($series->sum(function (array $one) use ($field): float {
            $recorded = match ($field) {
                'count' => $one['count'],
                'errorCount' => $one['errorCount'],
                default => $one['metrics'][$field] ?? 0,
            };

            return $one['estimated'][$field] ?? ($recorded / $one['sampleRate']);
        }));
    }

    /**
     * Series grouped by the given dimensions (across releases and sample rates), each group
     * mapped to a row that starts with those dimensions, the largest `$sortBy` first.
     *
     * @param  Collection<int, Series>  $series
     * @param  list<string>  $dimensions
     * @param  callable(Collection<int, Series>): array<string, mixed>  $row
     * @param  (callable(array<string, mixed>): bool)|null  $filter
     * @return list<array<string, mixed>>
     */
    private function table(Collection $series, array $dimensions, callable $row, string $sortBy = 'count', bool $isDescending = true, ?callable $filter = null): array
    {
        $rows = $series
            ->groupBy(fn (array $one): string => implode("\0", array_map(fn (string $dimension): string => $one['dimensions'][$dimension] ?? '', $dimensions)))
            ->map(function (Collection $group) use ($dimensions, $row): array {
                /** @var Series $first */
                $first = $group->first();

                return [
                    ...array_combine($dimensions, array_map(fn (string $dimension): string => $first['dimensions'][$dimension] ?? '', $dimensions)),
                    ...$row($group),
                    'lastAt' => $group->max('lastAt')?->toIso8601ZuluString(),
                ];
            });
        $matches = $filter === null ? $rows : $rows->filter($filter);

        return array_values($matches->sortBy($sortBy, SORT_REGULAR, $isDescending)->take(self::TABLE_LIMIT)->all());
    }

    /**
     * Timed series (requests, slow queries, jobs, tasks, outgoing HTTP, queue wait, commands):
     * totals and percentiles, with the outcome split for jobs and scheduled tasks.
     *
     * @param  Collection<int, Series>  $series
     * @param  list<string>  $dimensions
     * @return list<array<string, mixed>>
     */
    public function timedTable(Collection $series, array $dimensions, ?RuntimeRoutesQueryData $routeFilters = null): array
    {
        return $this->table($series, $dimensions, fn (Collection $group): array => [
            ...$this->totals($group),
            // An object even when empty, so JSON always carries a map of outcome => count (#439).
            'outcomes' => (object) $group->groupBy(fn (array $one): string => $one['dimensions']['outcome'] ?? '')
                ->filter(fn (Collection $rows, string $outcome): bool => $outcome !== '')
                ->map(fn (Collection $rows): int => $this->estimate($rows, 'count'))
                ->all(),
        ],
            sortBy: $routeFilters->sortColumn ?? 'count',
            isDescending: $routeFilters->isDescending ?? true,
            filter: $routeFilters?->isErrorsOnly === true ? fn (array $row): bool => $row['errors'] > 0 : null,
        );
    }

    /**
     * Peak memory per route or job: the average and the largest peak (MB) of the recorded runs.
     *
     * @param  Collection<int, Series>  $series
     * @param  list<string>  $dimensions
     * @return list<array<string, mixed>>
     */
    private function memoryTable(Collection $series, array $dimensions): array
    {
        return $this->table($series, $dimensions, function (Collection $group): array {
            $recorded = $group->sum('count');

            return [
                'count' => $this->estimate($group, 'count'),
                'averageMb' => $recorded > 0 ? round($group->sum(fn (array $one): float => (float) $one['metrics']['totalMb']) / $recorded, 1) : null,
                'maxMb' => $group->isEmpty() ? null : round((float) $group->max(fn (array $one): float => (float) $one['metrics']['maxMb']), 1),
            ];
        });
    }

    /**
     * Counted series (mail, notifications, deprecations): estimated count and failures.
     *
     * @param  Collection<int, Series>  $series
     * @param  list<string>  $dimensions
     * @return list<array<string, mixed>>
     */
    private function countTable(Collection $series, array $dimensions): array
    {
        return $this->table($series, $dimensions, fn (Collection $group): array => [
            'count' => $this->estimate($group, 'count'),
            'errors' => $this->estimate($group, 'errorCount'),
        ]);
    }

    /**
     * Cache events per store and key prefix with their hit rate (hits / (hits + misses), in %),
     * and the hit rate of all of them.
     *
     * @param  Collection<int, Series>  $series
     * @param  Collection<int, Series>  $wholeRange
     * @return array{hits: int, misses: int, hitRate: float|null, hint: string|null, rows: list<array<string, mixed>>}
     */
    private function cache(Collection $series, Collection $wholeRange): array
    {
        $counters = fn (Collection $group): array => [
            'hits' => $hits = $this->estimate($group, 'hits'),
            'misses' => $misses = $this->estimate($group, 'misses'),
            'hitRate' => $hits + $misses > 0 ? round($hits / ($hits + $misses) * 100, 1) : null,
        ];

        return [
            ...$counters($wholeRange),
            // The cache type is off by default in excubia-core: say so, so zeros do not read as "no cache use" (MCP, assistant).
            'hint' => $wholeRange->isEmpty() ? self::CACHE_NOT_COLLECTED_HINT : null,
            'rows' => $this->table($series, ['store', 'keyPrefix'], fn (Collection $group): array => [
                'count' => $this->estimate($group, 'count'),
                ...$counters($group),
                'writes' => $this->estimate($group, 'writes'),
                'deletes' => $this->estimate($group, 'deletes'),
            ]),
        ];
    }

    /**
     * Log entries per level (most severe first, then levels this app does not know), per level and channel (null for entries
     * without one), and error-level entries per bucket of the range.
     *
     * @param  Collection<int, Series>  $series
     * @return array{levels: list<array{level: string, count: int}>, rows: list<array<string, mixed>>, timeline: list<array{at: string, count: int}>}
     */
    private function logLevels(Project $project, Collection $series, TimeRangeData $range): array
    {
        [$levelSeries] = $this->boundedSeries($project, $range, RuntimeTypeEnum::LogLevel, ['level']);
        $byLevel = $levelSeries->groupBy(fn (array $one): string => $one['dimensions']['level'] ?: 'unknown');
        $levels = [];

        // Levels this app does not know (#169) follow the known ones, by name.
        $unknownLevels = $byLevel->keys()->map(fn (int|string $level): string => (string) $level)->diff(self::LOG_LEVELS)->sort()->values()->all();

        foreach ([...self::LOG_LEVELS, ...$unknownLevels] as $level) {
            $group = $byLevel->get($level);

            if ($group !== null) {
                $levels[] = ['level' => $level, 'count' => $this->estimate($group, 'count')];
            }
        }

        $timeline = $series->isEmpty() ? [] : $this->timeline(
            $this->window($project, RuntimeTypeEnum::LogLevel, $range->from, $range->until)->whereIn('dimensions->level', self::ERROR_LOG_LEVELS),
            $range,
        );

        return [
            'levels' => $levels,
            'rows' => array_map(
                fn (array $row): array => [...$row, 'channel' => $row['channel'] === '' ? null : $row['channel']],
                $this->table($series, ['level', 'channel'], fn (Collection $group): array => [
                    'count' => $this->estimate($group, 'count'),
                ]),
            ),
            'timeline' => array_map(fn (array $point): array => ['at' => $point['at'], 'count' => $point['count']], $timeline),
        ];
    }

    /**
     * N+1 query shapes: estimated occurrences (requests or jobs where the shape repeated), the
     * average and the largest number of repeats in one.
     *
     * @param  Collection<int, Series>  $series
     * @return list<array<string, mixed>>
     */
    private function duplicateQueries(Collection $series): array
    {
        return $this->table($series, ['origin', 'name', 'sql', 'connection'], function (Collection $group): array {
            $recorded = $group->sum('count');

            return [
                'count' => $this->estimate($group, 'count'),
                'averageRepeats' => $recorded > 0 ? round($group->sum(fn (array $one): float => (float) $one['metrics']['totalRepeats']) / $recorded, 1) : null,
                'maxRepeats' => (int) $group->max(fn (array $one): float => (float) $one['metrics']['maxRepeats']),
            ];
        });
    }

    /** @return array{list<array<string, mixed>>, int} */
    private function servers(Project $project, TimeRangeData $range): array
    {
        $driver = $this->driver();
        $server = 'coalesce('.$this->jsonText($driver, 'dimensions', 'server').", '')";
        $samples = $this->window($project, RuntimeTypeEnum::Server, $range->from, $range->until);
        $latest = (clone $samples)->selectRaw("{$server} as server_name, max(bucket) as latest_bucket")
            ->groupByRaw($server);
        $total = $samples->newQuery()->fromSub(clone $latest, 'servers')->count();
        $latest->orderBy('server_name')->limit(self::TABLE_LIMIT);
        $samples->joinSub($latest, 'latest', fn ($join) => $join->on('bucket', '=', 'latest.latest_bucket')->whereRaw("{$server} = latest.server_name"))
            ->select(['latest.server_name', 'latest.latest_bucket'])->groupBy('latest.server_name', 'latest.latest_bucket')->orderBy('latest.server_name');
        $container = $this->jsonText($driver, 'metrics', 'isContainer');
        $textType = in_array($driver, ['mysql', 'mariadb'], true) ? 'char' : 'text';
        $samples->selectRaw("max(case when cast({$container} as {$textType}) in ('true', '1') then 1 else 0 end) as is_container");

        foreach (array_keys(RuntimeTypeEnum::Server->metrics()) as $metric) {
            if ($metric !== 'isContainer') {
                $number = $this->jsonNumber($driver, 'metrics', $metric);
                $samples->selectRaw("max({$number}) as {$metric}");
            }
        }

        $rows = $samples->get()->map(function (object $sample): array {
            $values = array_change_key_case((array) $sample);
            $metrics = ['isContainer' => (bool) $sample->is_container];

            foreach (array_keys(RuntimeTypeEnum::Server->metrics()) as $metric) {
                if ($metric !== 'isContainer') {
                    $value = $values[strtolower($metric)];
                    $metrics[$metric] = $value === null ? null : (float) $value;
                }
            }

            return ['server' => (string) $sample->server_name, ...$metrics, 'lastAt' => CarbonImmutable::parse($sample->latest_bucket, 'UTC')->toIso8601ZuluString()];
        })->values()->all();

        return [array_values($rows), $total];
    }

    /**
     * Octane workers (#168) per server, Octane server and worker type: estimated requests, tasks,
     * ticks, worker starts and stops and errors; the most memory after a request and its largest
     * growth since a worker's first request, flagged as a possible leak above
     * OCTANE_LEAK_GROWTH_MB; and the requests a worker handled before it stopped (average and
     * most), with `octane.max_requests` from the latest report's laravel-octane-config check
     * (null when that check did not report it).
     *
     * @param  Collection<int, Series>  $series
     * @return array{config: array{server: string|null, maxRequests: int|null}|null, leakGrowthMb: int, rows: list<array<string, mixed>>}
     */
    private function octane(Project $project, Collection $series): array
    {
        $rows = $this->table($series, ['server', 'octaneServer', 'workerType'], function (Collection $group): array {
            $metric = fn (string $name): float => (float) $group->max(fn (array $one): float => (float) $one['metrics'][$name]);
            $counters = [];

            foreach (RuntimeTypeEnum::OCTANE_COUNTERS as $counter) {
                $counters[$counter] = $this->estimate($group, $counter);
            }

            // Both are the recorded stops' own counts, so the average is not scaled by sample rate.
            $recordedStops = $group->sum(fn (array $one): float => (float) $one['metrics']['workerStops']);
            $maxGrowthMb = round($metric('maxGrowthMb'), 3);

            return [
                'requests' => $counters['requests'],
                'tasks' => $counters['tasks'],
                'ticks' => $counters['ticks'],
                'workerStarts' => $counters['workerStarts'],
                'workerStops' => $counters['workerStops'],
                'errors' => $this->estimate($group, 'errorCount'),
                'maxMb' => round($metric('maxMb'), 3),
                'maxGrowthMb' => $maxGrowthMb,
                'isPossibleLeak' => $maxGrowthMb >= self::OCTANE_LEAK_GROWTH_MB,
                'averageRequestsAtStop' => $recordedStops > 0 ? round($group->sum(fn (array $one): float => (float) $one['metrics']['totalRequestsAtStop']) / $recordedStops, 1) : null,
                'maxRequestsAtStop' => $recordedStops > 0 ? (int) $metric('maxRequestsAtStop') : null,
            ];
        }, 'requests');

        return ['config' => $rows === [] ? null : $this->octaneConfig($project), 'leakGrowthMb' => self::OCTANE_LEAK_GROWTH_MB, 'rows' => $rows];
    }

    /**
     * `server` and `maxRequests` of the laravel-octane-config findings of the latest report
     * (`$defs.laravelOctaneConfigDetails`), or null when that report has none.
     *
     * @return array{server: string|null, maxRequests: int|null}|null
     */
    private function octaneConfig(Project $project): ?array
    {
        $details = $this->latestDetails($project, self::OCTANE_CONFIG_CHECK, 'maxRequests');

        return $details === null ? null : [
            'server' => is_string($details['server'] ?? null) ? $details['server'] : null,
            'maxRequests' => is_int($details['maxRequests']) ? $details['maxRequests'] : null,
        ];
    }

    /**
     * Reverb servers (#175) per server and Reverb app id: estimated messages received and sent,
     * connections opened, rejected and pruned, errors, and channels created and removed by name
     * prefix; the peak of the `maxConnections` gauge (not scaled by sample rate). `check` is
     * the latest report's laravel-reverb reading, null when that report has none. It does not
     * depend on the runtime type, which is off by default in the core.
     *
     * @param  Collection<int, Series>  $series
     * @return array{check: array{isReachable: bool, latencyMs: float|null}|null, rows: list<array<string, mixed>>}
     */
    private function reverb(Project $project, Collection $series): array
    {
        $rows = $this->table($series, ['server', 'appId'], function (Collection $group): array {
            $counter = fn (string $name): int => $this->estimate($group, $name);
            $channels = fn (string $event): array => array_combine(
                self::REVERB_CHANNEL_PREFIXES,
                array_map(fn (string $prefix): int => $counter($prefix.'Channels'.$event), self::REVERB_CHANNEL_PREFIXES),
            );

            return [
                'messagesReceived' => $counter('messagesReceived'),
                'messagesSent' => $counter('messagesSent'),
                'connectionsOpened' => $counter('connectionsOpened'),
                'connectionsRejected' => $counter('connectionsRejected'),
                'connectionsPruned' => $counter('connectionsPruned'),
                'errors' => $this->estimate($group, 'errorCount'),
                'channelsCreated' => $channels('Created'),
                'channelsRemoved' => $channels('Removed'),
                'peakConnections' => (int) $group->max(fn (array $one): float => (float) $one['metrics']['maxConnections']),
            ];
        }, 'messagesSent');
        $details = $this->latestDetails($project, self::REVERB_CHECK, 'isReachable');

        return [
            'check' => $details === null ? null : [
                'isReachable' => $details['isReachable'] === true,
                'latencyMs' => is_int($details['latencyMs'] ?? null) || is_float($details['latencyMs'] ?? null) ? (float) $details['latencyMs'] : null,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * The `details` of the first finding of a check in the latest report that carry the given
     * key, or null when that report has none.
     *
     * @return array<string, mixed>|null
     */
    private function latestDetails(Project $project, string $checkId, string $key): ?array
    {
        foreach ((array) ($project->latestReport?->report['checks'] ?? []) as $check) {
            if (! is_array($check) || ($check['checkId'] ?? null) !== $checkId) {
                continue;
            }

            foreach ((array) ($check['findings'] ?? []) as $finding) {
                $details = is_array($finding) ? ($finding['details'] ?? null) : null;

                if (is_array($details) && array_key_exists($key, $details)) {
                    return $details;
                }
            }
        }

        return null;
    }

    /**
     * Laravel Cashier webhooks (#178) per provider and event type: estimated received, handled
     * and failed webhooks with the failure rate (%), durations with p95, and the payment signals
     * (failed payments, payments needing action, canceled subscriptions), with their totals over
     * the range. Webhooks of an event type Cashier has no handler for are neither handled nor
     * failed.
     *
     * @param  Collection<int, Series>  $series
     * @param  Collection<int, Series>  $wholeRange
     * @return array{totals: array{paymentFailed: int, paymentActionRequired: int, subscriptionCanceled: int}, rows: list<array<string, mixed>>}
     */
    private function billing(Collection $series, Collection $wholeRange): array
    {
        $signals = fn (Collection $group): array => [
            'paymentFailed' => $this->estimate($group, 'paymentFailedCount'),
            'paymentActionRequired' => $this->estimate($group, 'paymentActionRequiredCount'),
            'subscriptionCanceled' => $this->estimate($group, 'subscriptionCanceledCount'),
        ];

        return [
            'totals' => $signals($wholeRange),
            'rows' => $this->table($series, ['provider', 'eventType'], function (Collection $group) use ($signals): array {
                $totals = $this->totals($group);

                return [
                    ...$totals,
                    'handled' => $this->estimate($group, 'handledCount'),
                    'errorRate' => $totals['count'] > 0 ? round($totals['errors'] / $totals['count'] * 100, 1) : null,
                    ...$signals($group),
                ];
            }),
        ];
    }

    /**
     * Laravel authentication (#180) per guard: estimated successful and failed logins with the
     * failure rate (% of login attempts, null without any), lockouts and Sanctum token
     * authentications. `count` is every event recorded and orders the rows.
     *
     * @param  Collection<int, Series>  $series
     * @return list<array<string, mixed>>
     */
    private function auth(Collection $series): array
    {
        return $this->table($series, ['guard'], function (Collection $group): array {
            $logins = $this->estimate($group, 'loginCount');
            $failed = $this->estimate($group, 'errorCount');

            return [
                'count' => $this->estimate($group, 'count'),
                'logins' => $logins,
                'failed' => $failed,
                'failureRate' => $logins + $failed > 0 ? round($failed / ($logins + $failed) * 100, 1) : null,
                'lockouts' => $this->estimate($group, 'lockoutCount'),
                'tokenAuthentications' => $this->estimate($group, 'tokenAuthenticationCount'),
            ];
        });
    }

    /**
     * Laravel Scout (#184) per model class, engine and operation: estimated index and remove
     * jobs with the failed ones and their rate (%), the records they carried, and job durations
     * with p95; for `search` the searches started, without durations (core sends none). Index
     * updates with `scout.queue` off are not recorded by core.
     *
     * @param  Collection<int, Series>  $series
     * @return list<array<string, mixed>>
     */
    private function scout(Collection $series): array
    {
        return $this->table($series, ['model', 'engine', 'operation'], function (Collection $group): array {
            $totals = $this->totals($group);

            return [
                ...$totals,
                'errorRate' => $totals['count'] > 0 ? round($totals['errors'] / $totals['count'] * 100, 1) : null,
                'records' => $this->estimate($group, 'modelCount'),
            ];
        });
    }

    /**
     * Laravel Pennant (#189) per feature over the range: estimated checks (active plus inactive),
     * the active share (%, null without checks), first resolutions for a scope and checks of an
     * undefined feature, and whether core hashed the name. Next to them the stale flags of
     * stalePennantFeatures(), which look further back than the range.
     *
     * @param  Collection<int, Series>  $series
     * @return array{staleAfterDays: int, staleWindowDays: int, staleTotal: int, stale: list<array{feature: string, isHashed: bool, value: 'active'|'inactive', checks: int}>, rows: list<array<string, mixed>>}
     */
    private function pennant(Project $project, Collection $series, CarbonImmutable $now): array
    {
        $staleAfterDays = $this->settings->pennantStaleAfterDays();
        // Older minutes are pruned, so a retention shorter than the setting caps the window.
        $staleWindowDays = min($staleAfterDays, $this->settings->runtimeRetentionDays());

        [$stale, $staleTotal] = $this->stalePennantFeatures($project, $staleWindowDays, $now);

        return [
            'staleAfterDays' => $staleAfterDays,
            'staleWindowDays' => $staleWindowDays,
            'stale' => $stale,
            'staleTotal' => $staleTotal,
            'rows' => $this->table($series, ['feature'], function (Collection $group): array {
                $active = $this->estimate($group, 'activeCount');
                $inactive = $this->estimate($group, 'inactiveCount');

                return [
                    'isHashed' => preg_match(self::PENNANT_HASHED_FEATURE, (string) ($group->first()['dimensions']['feature'] ?? '')) === 1,
                    'count' => $this->estimate($group, 'count'),
                    'checks' => $active + $inactive,
                    'active' => $active,
                    'inactive' => $inactive,
                    'activeShare' => $active + $inactive > 0 ? round($active / ($active + $inactive) * 100, 1) : null,
                    'resolved' => $this->estimate($group, 'resolvedCount'),
                    'unknown' => $this->estimate($group, 'unknownCount'),
                ];
            }),
        ];
    }

    /**
     * Stale Pennant flags (#189; core sends no check for them): features checked on each of the
     * `$days` whole UTC days before today whose checks over those days and today all found the
     * same value, so the flag can be removed. `value` is that value; `checks` the estimated
     * checks of the window. Summed per feature and day in SQL. With the window as long as the
     * retention, its first day is partly pruned already.
     *
     * @return array{list<array{feature: string, isHashed: bool, value: 'active'|'inactive', checks: int}>, int}
     */
    private function stalePennantFeatures(Project $project, int $days, CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $driver = (new RuntimeAggregate)->getConnection()->getDriverName();
        $active = $this->jsonNumber($driver, 'metrics', 'activeCount');
        $inactive = $this->jsonNumber($driver, 'metrics', 'inactiveCount');

        $feature = 'coalesce('.$this->jsonText($driver, 'dimensions', 'feature').", '')";
        $activeTotal = "round(sum(1.0 * coalesce({$active}, 0) / sample_rate), 0)";
        $inactiveTotal = "round(sum(1.0 * coalesce({$inactive}, 0) / sample_rate), 0)";
        $checkedDays = "count(distinct case when coalesce({$active}, 0) + coalesce({$inactive}, 0) > 0 and date(bucket) < ? then date(bucket) end)";
        $query = $this->window($project, RuntimeTypeEnum::Pennant, $today->subDays($days))
            ->selectRaw("{$feature} as feature, {$activeTotal} as active, {$inactiveTotal} as inactive")
            ->groupByRaw($feature)->havingRaw("{$checkedDays} >= ? and ({$activeTotal} = 0 or {$inactiveTotal} = 0)", [$today->toDateString(), $days]);

        $total = $query->newQuery()->fromSub(clone $query, 'stale_features')->count();
        $features = $query->orderByRaw("{$activeTotal} + {$inactiveTotal} desc")->orderBy('feature')->limit(self::TABLE_LIMIT)->get();
        $rows = [];

        foreach ($features as $row) {
            $rows[] = $this->staleFeatureRow((string) $row->feature, (int) $row->active, (int) $row->inactive);
        }

        return [$rows, $total];
    }

    /** @return array{feature: string, isHashed: bool, value: 'active'|'inactive', checks: int} */
    private function staleFeatureRow(string $feature, int $active, int $inactive): array
    {
        return [
            'feature' => $feature,
            'isHashed' => preg_match(self::PENNANT_HASHED_FEATURE, $feature) === 1,
            'value' => $inactive === 0 ? 'active' : 'inactive',
            'checks' => $active + $inactive,
        ];
    }
}
