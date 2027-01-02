<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertEventEnum;
use App\Enums\RuntimeTypeEnum;
use App\Enums\SeverityEnum;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The live health of a project (#115), from the minute-level `health` samples of the last
 * WINDOW_MINUTES: per check and server, the samples of each minute merged (releases and sample
 * rates apart) and the readings that are not `skipped`, newest first. A `skipped` sample has no
 * reading: it is never read as a failure or as a recovery.
 *
 * A server's status is its latest reading; a check's status is the worst of its servers'. A
 * check starts failing when one server's last FAILING_READINGS readings all fail (debounce),
 * and recovers when no server's latest reading fails any more. With samples more than
 * DEBOUNCE_MINUTES apart one failing reading is enough. A server without a sample of
 * the check for staleMinutes() is stale (#143): the alerts ignore it, and `health.stale` says
 * it went silent. When every server is stale nothing recovers: silence is never a recovery.
 *
 * @phpstan-type HealthServer array{server: string, status: string, severity: string, findingCount: int, fingerprints: list<string>, lastSampleAt: string, isStale: bool, readings: list<string>}
 * @phpstan-type HealthCheck array{checkId: string, status: string, severity: string, findingCount: int, fingerprints: list<string>, lastSampleAt: string, servers: list<HealthServer>}
 */
class HealthStatusService
{
    public const WINDOW_MINUTES = 60;

    /** The newest health readings of the window one project's status reads. */
    public const SAMPLE_LIMIT = 5000;

    /** Consecutive failing readings of one server before `health.failed`. */
    public const FAILING_READINGS = 2;

    /** Push intervals up to this debounce a failure; with a longer one the second reading would double the delay of the alert. */
    private const DEBOUNCE_MINUTES = 5;

    /** Minutes past the push interval after which a silent server is stale. */
    private const STALE_GRACE_MINUTES = 4;

    /** A server without a sample for this long is stale: shown so, left out of the alerts, and `health.stale`. */
    public static function staleMinutes(): int
    {
        return self::pushIntervalMinutes() + self::STALE_GRACE_MINUTES;
    }

    /** The failing readings in a row that alert: one when samples are sparse. */
    public static function failingReadings(): int
    {
        return self::pushIntervalMinutes() > self::DEBOUNCE_MINUTES ? 1 : self::FAILING_READINGS;
    }

    /** `server` and `health` are sampled once per push. */
    private static function pushIntervalMinutes(): int
    {
        return config()->integer('excubia.push_interval_minutes', 15);
    }

    /**
     * The checks with samples in the window, failing first, then by check id.
     *
     * @return list<HealthCheck>
     */
    public function checks(Project $project, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        // shortcut: the newest SAMPLE_LIMIT readings of the hour, so a sender inventing check or
        // server names cannot grow the page or the alert run; page by check if real fleets reach it.
        $samples = $this->samples($now)
            ->where('project_id', $project->id)
            ->orderByDesc('id')
            ->limit(self::SAMPLE_LIMIT)
            ->get(['dimensions', 'bucket', 'metrics']);

        return $this->checksFromSamples($samples, $now);
    }

    /** @return Builder<RuntimeAggregate> */
    private function samples(CarbonImmutable $now): Builder
    {
        return RuntimeAggregate::query()
            ->where('type', RuntimeTypeEnum::Health->value)
            ->where('bucket', '>=', $now->subMinutes(self::WINDOW_MINUTES))
            ->orderByDesc('bucket');
    }

    /**
     * @param  iterable<RuntimeAggregate>  $samples  A single project's readings, newest first.
     * @return list<HealthCheck>
     */
    private function checksFromSamples(iterable $samples, CarbonImmutable $now): array
    {
        /** @var array<string, array<string, array<string, array<string, mixed>>>> $minutes check id → server → bucket → merged metrics */
        $minutes = [];

        foreach ($samples as $sample) {
            $checkId = (string) ($sample->dimensions['checkId'] ?? '');
            $server = (string) ($sample->dimensions['server'] ?? '');
            $bucket = $sample->bucket->toIso8601ZuluString();
            $minutes[$checkId][$server][$bucket] = RuntimeTypeEnum::Health->mergeMetrics($minutes[$checkId][$server][$bucket] ?? [], $sample->metrics ?? []);
        }

        $checks = [];

        foreach ($minutes as $checkId => $servers) {
            ksort($servers);
            $rows = [];

            foreach ($servers as $server => $buckets) {
                $readings = array_values(array_filter($buckets, fn (array $metrics): bool => ($metrics['status'] ?? 'skipped') !== 'skipped'));
                // Buckets are newest first, from the query order; a server row always has one.
                $newestBucket = (string) array_key_first($buckets);
                $rows[] = [
                    'server' => (string) $server,
                    ...$this->reading($readings[0] ?? $buckets[$newestBucket] ?? []),
                    'lastSampleAt' => $newestBucket,
                    'isStale' => CarbonImmutable::parse($newestBucket)->lessThan($now->subMinutes(self::staleMinutes())),
                    'readings' => array_map(fn (array $metrics): string => (string) $metrics['status'], $readings),
                ];
            }

            $checks[] = [
                'checkId' => (string) $checkId,
                ...$this->reading(array_reduce($rows, fn (array $merged, array $row): array => RuntimeTypeEnum::Health->mergeMetrics($merged, $row), [])),
                // ISO 8601 UTC strings sort like the times they hold.
                'lastSampleAt' => array_reduce($rows, fn (string $latest, array $row): string => max($latest, $row['lastSampleAt']), ''),
                'servers' => $rows,
            ];
        }

        usort($checks, fn (array $left, array $right): int => [array_search($left['status'], RuntimeTypeEnum::HEALTH_STATUSES, true), $left['checkId']]
            <=> [array_search($right['status'], RuntimeTypeEnum::HEALTH_STATUSES, true), $right['checkId']]);

        return $checks;
    }

    /**
     * The live health for the project overview: checks() without the fingerprints and readings.
     *
     * @return list<array<string, mixed>>
     */
    public function forPage(Project $project, ?CarbonImmutable $now = null): array
    {
        return array_map(fn (array $check): array => [
            ...array_diff_key($check, ['fingerprints' => true]),
            'servers' => array_map(fn (array $server): array => array_intersect_key($server, array_flip(['server', 'status', 'lastSampleAt', 'isStale'])), $check['servers']),
        ], $this->checks($project, $now));
    }

    /**
     * The live health of each project in the dashboard list (#143), keyed by slug, for the
     * projects with samples in the window: the worst check status, the number of checks and of
     * failing checks, and whether a server is stale.
     *
     * @param  iterable<Project>  $projects
     * @return array<string, array{status: string, checks: int, failingChecks: int, hasStaleServers: bool}>
     */
    public function summaries(iterable $projects, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $slugsByProjectId = [];

        foreach ($projects as $project) {
            $slugsByProjectId[$project->id] = $project->slug;
        }

        if ($slugsByProjectId === []) {
            return [];
        }

        // One query for the page, with checks()'s SAMPLE_LIMIT newest readings per project.
        $ranked = $this->samples($now)->reorder()
            ->whereIntegerInRaw('project_id', array_keys($slugsByProjectId))
            ->select(['id', 'project_id', 'dimensions', 'bucket', 'metrics'])
            ->selectRaw('row_number() over (partition by project_id order by bucket desc, id desc) as sample_rank');
        $samplesByProjectId = RuntimeAggregate::query()->fromSub($ranked, 'runtime_aggregates')
            ->where('sample_rank', '<=', self::SAMPLE_LIMIT)
            ->orderByDesc('bucket')
            ->orderByDesc('id')
            ->get()
            ->groupBy('project_id');
        $summaries = [];

        foreach ($samplesByProjectId as $projectId => $samples) {
            $checks = $this->checksFromSamples($samples, $now);
            $summaries[$slugsByProjectId[$projectId]] = [
                // The checks are sorted with the worst status first.
                'status' => $checks[0]['status'],
                'checks' => count($checks),
                'failingChecks' => count(array_filter($checks, fn (array $check): bool => $check['status'] === 'fail')),
                'hasStaleServers' => array_any($checks, fn (array $check): bool => array_any($check['servers'], fn (array $server): bool => $server['isStale'])),
            ];
        }

        return $summaries;
    }

    /**
     * The servers stale on every check they sent in the window, with their latest sample: a
     * server that stopped sending, not one check turned off.
     *
     * @param  list<HealthCheck>  $checks  from checks()
     * @return array<array-key, string> server → its latest sample (ISO 8601 UTC). PHP stores numeric server names as integer keys.
     */
    public function staleServers(array $checks): array
    {
        $latest = [];
        $isStale = [];

        foreach ($checks as $check) {
            foreach ($check['servers'] as $server) {
                $latest[$server['server']] = max($latest[$server['server']] ?? '', $server['lastSampleAt']);
                $isStale[$server['server']] = ($isStale[$server['server']] ?? true) && $server['isStale'];
            }
        }

        return array_intersect_key($latest, array_filter($isStale));
    }

    /**
     * The sorted fingerprints of the servers whose latest reading fails: the failure a
     * `health.failed` names, and re-alerts on when it changes (#143).
     *
     * @param  list<HealthServer>  $servers
     * @return list<string>
     */
    public function failingFingerprints(array $servers): array
    {
        $fingerprints = [];

        foreach ($servers as $server) {
            if ($server['status'] === 'fail') {
                $fingerprints = [...$fingerprints, ...$server['fingerprints']];
            }
        }

        $fingerprints = array_values(array_unique($fingerprints));
        sort($fingerprints);

        return $fingerprints;
    }

    /**
     * The alert a check's readings call for, given whether it is alerted as failing now:
     * `health.failed` when a server's last `$failingReadings` readings all fail, `health.recovered`
     * when it was failing and no server's latest reading fails, otherwise none.
     *
     * @param  list<list<string>>  $readings  per server, the non-skipped statuses newest first
     */
    public function transition(array $readings, bool $isFailing, int $failingReadings = self::FAILING_READINGS): ?AlertEventEnum
    {
        $readings = array_values(array_filter($readings, fn (array $statuses): bool => $statuses !== []));

        if (! $isFailing) {
            foreach ($readings as $statuses) {
                $latest = array_slice($statuses, 0, $failingReadings);

                if (count($latest) === $failingReadings && array_unique($latest) === ['fail']) {
                    return AlertEventEnum::HealthFailed;
                }
            }

            return null;
        }

        $isStillFailing = array_any($readings, fn (array $statuses): bool => $statuses[0] === 'fail');

        return $readings !== [] && ! $isStillFailing ? AlertEventEnum::HealthRecovered : null;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array{status: string, severity: string, findingCount: int, fingerprints: list<string>}
     */
    private function reading(array $metrics): array
    {
        return [
            'status' => is_string($metrics['status'] ?? null) ? $metrics['status'] : 'skipped',
            'severity' => is_string($metrics['severity'] ?? null) ? $metrics['severity'] : SeverityEnum::Info->value,
            'findingCount' => (int) ($metrics['findingCount'] ?? 0),
            'fingerprints' => array_values(array_filter((array) ($metrics['fingerprints'] ?? []), 'is_string')),
        ];
    }
}
