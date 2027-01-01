<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SeverityEnum;
use App\Models\HealthReport;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Daily findings across projects for the dashboard trend: for each day, the severity counts
 * of every project's latest report received by the end of that day, summed. A project with no
 * report yet adds nothing.
 *
 * The trend starts at the first day with a report when that day falls inside the period, so a
 * new install does not draw a chart of mostly empty days (#295). With no report at all the
 * trend is empty.
 */
class FindingsTrendService
{
    /**
     * Aggregate each project's report-to-report changes by day. Only one row per day leaves SQL.
     *
     * @param  Builder<Project>  $projects
     * @return list<array{date: string, critical: int, high: int, medium: int, low: int, info: int}>
     */
    public function dailyFor(Builder $projects, int $days): array
    {
        $now = CarbonImmutable::instance(Date::now());
        $from = $now->startOfDay()->subDays($days - 1);
        $snapshots = $this->snapshotQuery($projects, $from, $now)->reorder()->select(['health_reports.id', 'project_id', 'received_at'])
            ->selectRaw('case when received_at < ? then date(?) else date(received_at) end as report_day', [$from, $from->toDateString()]);
        $window = 'partition by project_id order by received_at, health_reports.id';

        foreach (['critical', 'high', 'medium', 'low', 'info'] as $severity) {
            // Individual counts can be unsigned; the change between reports can be negative.
            $count = "cast({$severity}_count as decimal(20, 0))";
            $snapshots->selectRaw("{$count} - coalesce(lag({$count}) over ({$window}), 0) as {$severity}_change");
        }

        $deltas = $snapshots->getQuery()->newQuery()->fromSub($snapshots, 'daily_changes')
            ->select('report_day')->selectRaw('sum(critical_change) as critical, sum(high_change) as high, sum(medium_change) as medium, sum(low_change) as low, sum(info_change) as info')
            ->groupBy('report_day')->orderBy('report_day')->get()->keyBy('report_day');
        $firstDay = $deltas->keys()->first();

        if (! is_string($firstDay)) {
            return [];
        }

        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0];
        $trend = [];

        for ($day = CarbonImmutable::parse($firstDay); $day->lte($now); $day = $day->addDay()) {
            $date = $day->toDateString();
            $change = $deltas->get($date);

            foreach (array_keys($counts) as $severity) {
                $counts[$severity] += (int) ($change->{$severity} ?? 0);
            }

            $trend[] = ['date' => $date, ...$counts];
        }

        return $trend;
    }

    /**
     * One point per day from the start of the period, or from the first day with a report when
     * that is later, up to today.
     *
     * @param  Collection<int, Project>  $projects  the projects the user may see
     * @return list<array{date: string, critical: int, high: int, medium: int, low: int, info: int}>
     */
    public function daily(Collection $projects, int $days = 30): array
    {
        $today = CarbonImmutable::instance(Date::now())->startOfDay();
        $from = $today->subDays($days - 1);

        $reports = $this->snapshots(array_values($projects->pluck('id')->all()), $from, CarbonImmutable::instance(Date::now()));
        $firstReport = $reports[0] ?? null;

        if ($firstReport === null) {
            return [];
        }

        $from = $from->max(CarbonImmutable::instance($firstReport->received_at)->startOfDay());

        $latestByProject = [];
        $trend = [];
        $cursor = 0;

        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $endOfDay = $day->endOfDay();

            while ($cursor < count($reports) && $reports[$cursor]->received_at->lte($endOfDay)) {
                $latestByProject[$reports[$cursor]->project_id] = $reports[$cursor];
                $cursor++;
            }

            $counts = array_fill_keys(SeverityEnum::values(), 0);

            foreach ($latestByProject as $report) {
                foreach (SeverityEnum::values() as $severity) {
                    $counts[$severity] += (int) $report->{$severity.'_count'};
                }
            }

            $trend[] = ['date' => $day->toDateString(), ...$counts];
        }

        /** @var list<array{date: string, critical: int, high: int, medium: int, low: int, info: int}> $trend */
        return $trend;
    }

    /**
     * The last report on each day of the window and each project's baseline before it.
     * The correlated baseline lookup uses the project/time index and fetches all projects
     * together. Only the project KPI counts passing checks, with a JSON projection so the
     * original payloads (including package inventories) stay on the database server.
     *
     * @param  list<int>  $projectIds
     * @return list<HealthReport>
     */
    public function snapshots(array $projectIds, CarbonImmutable $from, CarbonImmutable $until, bool $shouldIncludeChecks = false): array
    {
        $snapshots = $this->snapshotQuery(Project::query()->whereKey($projectIds), $from, $until);

        if ($shouldIncludeChecks) {
            $passCount = match ($snapshots->getModel()->getConnection()->getDriverName()) {
                'mysql', 'mariadb' => "coalesce(json_length(json_search(report, 'all', 'pass', null, '$.checks[*].status')), 0)",
                'pgsql' => <<<'SQL'
                    jsonb_array_length(jsonb_path_query_array(cast(report as jsonb), '$.checks[*] ? (@.status == "pass")'))
                    SQL,
                default => <<<'SQL'
                    (select count(*) from json_each(health_reports.report, '$.checks') as report_check
                        where json_extract(case when report_check.type = 'object' then report_check.value else '{}' end, '$.status') = 'pass')
                    SQL,
            };
            $snapshots->selectRaw($passCount.' as snapshot_pass_count');
        }

        return array_values($snapshots->get()->all());
    }

    /**
     * @param  Builder<Project>  $projects
     * @return Builder<HealthReport>
     */
    private function snapshotQuery(Builder $projects, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        $ranked = HealthReport::query()
            ->whereIn('project_id', (clone $projects)->reorder()->select('projects.id'))
            ->whereBetween('received_at', [$from, $until])
            ->selectRaw('id, row_number() over (partition by project_id, date(received_at) order by received_at desc, id desc) as daily_rank');
        $daily = DB::query()->fromSub($ranked, 'ranked_reports')->where('daily_rank', 1)->select('id');
        $previous = HealthReport::query()
            ->whereColumn('project_id', 'projects.id')
            ->where('received_at', '<', $from)
            ->latest('received_at')
            ->latest('id')
            ->limit(1)
            ->select('id');
        $baseline = (clone $projects)->reorder()->selectSub($previous, 'id')->toBase();

        // The baseline and daily IDs cannot overlap. Joining them once lets MySQL drive the
        // report lookup from that small set instead of reevaluating an IN/UNION per report.
        return HealthReport::query()
            ->joinSub($daily->unionAll($baseline), 'snapshot_ids', 'snapshot_ids.id', '=', 'health_reports.id')
            ->select(['health_reports.id', 'project_id', 'received_at', 'critical_count', 'high_count', 'medium_count', 'low_count', 'info_count'])
            ->orderBy('received_at')
            ->orderBy('health_reports.id');
    }
}
