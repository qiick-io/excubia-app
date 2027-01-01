<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\TimeRangeData;
use App\Enums\CheckCategoryEnum;
use App\Enums\ExceptionStatusEnum;
use App\Enums\RuntimeSupportStatusEnum;
use App\Enums\SeverityEnum;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\HealthReport;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * The issue-first dashboard (#77) for a set of projects and a period: key numbers compared with
 * the previous period, the top issues grouped across projects, runtimes near or past the end of
 * support, and the configuration (posture) checks that warn or fail. Everything is read from the
 * stored excubia-core reports: package names, versions, counts and ids, never personal data.
 *
 * @phpstan-type Counts array{critical: int, high: int, medium: int, low: int, info: int}
 */
class DashboardOverviewService
{
    /** Most grouped issues returned, so the page stays light. */
    public const TOP_ISSUES_LIMIT = 25;

    private const int DETAIL_PREVIEW_LIMIT = 100;

    private const int TOP_ISSUE_FINDINGS_LIMIT = 20;

    /** End-of-support dates listed up to this many days ahead. */
    private const END_OF_SUPPORT_HORIZON_DAYS = 365;

    public function __construct(
        private PortfolioReportService $portfolioReports,
        private ProjectStalenessService $staleness,
        private FixSuggestionService $fixes,
        private ReportHealthService $health,
        private DashboardHistoryService $history,
    ) {}

    /**
     * Configuration and infrastructure checks (#109) have their own block, apart from the
     * dependency findings.
     */
    private function isPosture(string $checkId): bool
    {
        return in_array(CheckCategoryEnum::forCheck($checkId), [CheckCategoryEnum::Configuration, CheckCategoryEnum::Infrastructure], true);
    }

    /**
     * Fleet license view (#108): each denied, copyleft or unknown license of the latest reports
     * with the projects and packages that use it, denied first, then by the number of projects.
     *
     * @param  list<array{project: array{slug: string, name: string}, finding: array<string, mixed>}>  $findings
     * @return list<array{license: string, kind: string, packages: list<string>, projects: list<array{slug: string, name: string}>}>
     */
    private function licenses(array $findings): array
    {
        $rows = [];

        foreach ($findings as ['project' => $project, 'finding' => $finding]) {
            foreach ($this->health->flaggedLicenses(['checks' => [['checkId' => 'dependency-licenses', 'findings' => [$finding]]]]) as $flagged) {
                foreach ($flagged['licenses'] === [] ? ['NOASSERTION'] : $flagged['licenses'] as $license) {
                    $key = $flagged['kind'].'|'.$license;
                    $rows[$key] ??= ['license' => $license, 'kind' => $flagged['kind'], 'packages' => [], 'projects' => []];
                    $rows[$key]['packages'][$flagged['package']] = $flagged['package'];
                    $rows[$key]['projects'][$project['slug']] = $project;
                }
            }
        }

        $kindRank = ['denied' => 0, 'copyleft' => 1, 'unknown' => 2];
        $rows = array_values(array_map(fn (array $row): array => [
            ...$row,
            'packages' => array_values($row['packages']),
            'projects' => array_values($row['projects']),
        ], $rows));
        usort($rows, fn (array $first, array $second): int => [$kindRank[$first['kind']], -count($first['projects']), $first['license']] <=> [$kindRank[$second['kind']], -count($second['projects']), $second['license']]);

        return $rows;
    }

    /**
     * @param  Collection<int, Project>  $projects  the displayed projects, with latestReport loaded
     * @param  Builder<Project>|null  $scope  all authorized projects matching the selected filters
     * @return array<string, mixed>
     */
    public function overview(Collection $projects, int $periodDays, ?User $onlyAssignedTo = null, ?Builder $scope = null): array
    {
        $today = CarbonImmutable::instance(Date::now());
        $previousAt = $today->subDays($periodDays);
        $scope ??= Project::query()->whereKey($projects->pluck('id')->all());
        $projectIds = (clone $scope)->reorder()->select('projects.id')->toBase();
        $current = $this->reportTotals($scope, $today);
        $previous = $this->reportTotals($scope, $previousAt, $previousAt);
        $projectTotals = (clone $scope)->toBase()->selectRaw('count(*) as total, sum(case when last_report_at is null or last_report_at < ? then 1 else 0 end) as stale', [$this->staleness->cutoff()])->first();
        $previews = $this->findingPreviews($scope, $onlyAssignedTo);
        $support = $this->endOfSupport($scope, $today);
        $topIssues = $this->topIssues($previews['rows']['topIssues'] ?? []);

        return [
            'kpis' => [
                'findings' => [
                    'open' => Finding::query()->whereIn('project_id', $projectIds)->active()->count(),
                    'counts' => $current['counts'],
                ],
                'atRisk' => ['value' => $current['atRisk'], 'previous' => $previous['reports'] === 0 ? null : $previous['atRisk']],
                'endOfSupport' => ['value' => $current['ending'], 'previous' => $previous['reports'] === 0 ? null : $previous['ending']],
                'stale' => ['value' => (int) ($projectTotals->stale ?? 0), 'total' => (int) ($projectTotals->total ?? 0)],
            ],
            'checkCounts' => $current['checks'],
            'topIssues' => $topIssues,
            'topIssuesTotal' => $previews['issueGroups'],
            'endOfSupport' => $support['rows'],
            'configuration' => $this->configuration($previews['rows']['configuration'] ?? []),
            'licenses' => $this->licenses($previews['rows']['licenses'] ?? []),
            'previewCoverage' => [
                'configuration' => ['shown' => count($previews['rows']['configuration'] ?? []), 'total' => $previews['totals']['configuration'] ?? 0],
                'licenses' => ['shown' => count($previews['rows']['licenses'] ?? []), 'total' => $previews['totals']['licenses'] ?? 0],
                'endOfSupport' => ['shown' => count($support['rows']), 'total' => $support['total']],
            ],
            ...$this->telemetry($projectIds, $today, $periodDays),
        ];
    }

    /**
     * Aggregate each scoped project's newest report as of the cutoff. The report payload stays
     * on the database server, even when the baseline spans the entire portfolio.
     *
     * @param  Builder<Project>  $scope
     * @return array{reports: int, atRisk: int, ending: int, counts: Counts, checks: array<string, int>}
     */
    private function reportTotals(Builder $scope, CarbonImmutable $at, ?CarbonImmutable $cutoff = null): array
    {
        $latestReportId = HealthReport::query()
            ->whereColumn('project_id', 'projects.id')
            ->when($cutoff !== null, fn (Builder $reports) => $reports->where('received_at', '<=', $cutoff))
            ->orderByDesc('received_at')->orderByDesc('id')->limit(1)->select('id');
        $reportIds = (clone $scope)->reorder()->selectSub($latestReportId, 'id');
        $totals = HealthReport::query()->joinSub($reportIds, 'portfolio_reports', 'portfolio_reports.id', '=', 'health_reports.id')->toBase()
            ->selectRaw('count(*) as reports, sum(case when worst_severity in (?, ?) then 1 else 0 end) as at_risk', [SeverityEnum::Critical->value, SeverityEnum::High->value]);
        $limit = $at->utc()->addDays(RuntimeSupportStatusEnum::ENDING_SOON_DAYS)->toDateString();
        $driver = (new HealthReport)->getConnection()->getDriverName();

        foreach (['php', 'laravel', 'node'] as $runtime) {
            $date = match ($driver) {
                'mysql', 'mariadb' => "json_unquote(json_extract(report, '$.project.{$runtime}.securitySupportEndsOn'))",
                'pgsql' => "(report->'project'->'{$runtime}'->>'securitySupportEndsOn')",
                default => "json_extract(report, '$.project.{$runtime}.securitySupportEndsOn')",
            };
            $totals->selectRaw("sum(case when {$date} <= ? then 1 else 0 end) as ending_{$runtime}", [$limit]);
        }

        $totals->selectRaw('sum(critical_count) as critical_total, sum(high_count) as high_total, sum(medium_count) as medium_total, sum(low_count) as low_total, sum(info_count) as info_total');

        if ($cutoff === null) {
            foreach (['pass', 'warn', 'fail', 'skipped'] as $status) {
                $matchingChecks = match ($driver) {
                    'mysql', 'mariadb' => "coalesce(json_length(json_search(report, 'all', '{$status}', null, '$.checks[*].status')), 0)",
                    'pgsql' => "jsonb_array_length(jsonb_path_query_array(cast(report as jsonb), '$.checks[*] ? (@.status == \"{$status}\")'))",
                    default => "(select count(*) from json_each(report, '$.checks') as item where json_extract(case when item.type = 'object' then item.value else '{}' end, '$.status') = '{$status}')",
                };
                $totals->addSelect(new Expression("sum({$matchingChecks}) as checks_{$status}"));
            }
        }

        $totalsRow = $totals->first();
        $checks = [];

        foreach (['pass', 'warn', 'fail', 'skipped'] as $status) {
            $checks[$status] = (int) ($totalsRow->{"checks_{$status}"} ?? 0);
        }

        /** @var Counts $counts */
        $counts = array_combine(SeverityEnum::values(), array_map(fn (string $severity): int => (int) ($totalsRow->{"{$severity}_total"} ?? 0), SeverityEnum::values()));

        return [
            'reports' => (int) ($totalsRow->reports ?? 0),
            'atRisk' => (int) ($totalsRow->at_risk ?? 0),
            'ending' => (int) ($totalsRow->ending_php ?? 0) + (int) ($totalsRow->ending_laravel ?? 0) + (int) ($totalsRow->ending_node ?? 0),
            'counts' => $counts,
            'checks' => $checks,
        ];
    }

    /**
     * The findings that warn or fail in the latest reports, grouped by check, package (or
     * subject) and advisory, worst first and then by the number of projects affected.
     * Configuration and infrastructure checks are left out: they have their own block.
     * Packages that repeat one check's message ("Latest release does not allow Laravel 14.")
     * then share one row with the list of packages (#291), so different problems stay visible.
     * With `$onlyAssignedTo`, only the findings assigned to that user count (#332), before the
     * limit, so the "Assigned to me" view is complete.
     *
     * @param  list<array{project: array{slug: string, name: string}, finding: array<string, mixed>, affected: int}>  $findings
     * @return list<array<string, mixed>>
     */
    private function topIssues(array $findings): array
    {
        $groups = [];

        foreach ($findings as ['project' => $project, 'finding' => $finding, 'affected' => $affected]) {
            $checkId = (string) ($finding['checkId'] ?? '');
            $details = is_array($finding['details'] ?? null) ? $finding['details'] : [];
            $package = is_string($details['package'] ?? null) ? $details['package'] : (string) ($finding['subject'] ?? '');
            $advisoryId = isset($finding['advisoryId']) ? (string) $finding['advisoryId'] : null;
            $key = implode('|', [$checkId, $package, $advisoryId ?? '']);
            $severity = SeverityEnum::tryFrom((string) ($finding['severity'] ?? '')) ?? SeverityEnum::Info;
            $locked = is_string($details['lockedVersion'] ?? null) ? ltrim($details['lockedVersion'], 'vV') : null;

            $message = (string) ($finding['message'] ?? '');
            $packageGroup = $key.'|'.$message;
            $group = $groups[$packageGroup] ?? [
                'key' => $key,
                'severity' => $severity,
                'checkId' => $checkId,
                'checkName' => $finding['checkName'] ?? null,
                'package' => $package,
                'message' => $message,
                'projectCount' => $affected,
                'fixHint' => (string) ($finding['fixHint'] ?? ''),
                'advisoryId' => $advisoryId,
                'evidenceUrl' => $finding['evidenceUrl'] ?? null,
                'targetMajor' => is_int($details['targetMajor'] ?? null) ? $details['targetMajor'] : null,
                'installed' => [],
                'fixedVersions' => [],
                'projects' => [],
                'fix' => $this->fixes->forFinding($finding),
            ];

            if ($severity->rank() < $group['severity']->rank()) {
                $group['severity'] = $severity;
            }

            if ($locked !== null) {
                $group['installed'][$locked] = $locked;
            }

            foreach ((array) ($details['fixedVersions'] ?? []) as $fixed) {
                if (is_string($fixed)) {
                    $group['fixedVersions'][$fixed] = $fixed;
                }
            }

            $group['projects'][$project['slug']] = [...$project, 'installed' => $locked];
            $groups[$packageGroup] = $group;
        }

        $keys = array_count_values(array_column($groups, 'key'));

        foreach ($groups as $groupKey => $group) {
            if ($keys[$group['key']] > 1) {
                $groups[$groupKey]['key'] = $groupKey;
            }
        }

        $issues = $this->groupRepeatedMessages(array_values($groups));
        usort($issues, fn (array $first, array $second): int => [$first['severity']->rank(), -$first['projectCount']] <=> [$second['severity']->rank(), -$second['projectCount']]);

        return array_map(fn (array $issue): array => [
            ...$issue,
            'severity' => $issue['severity']->value,
            'installed' => array_values($issue['installed']),
            'fixedVersions' => array_values($issue['fixedVersions']),
            'projects' => array_values($issue['projects']),
            'packages' => array_map(fn (array $member): array => [
                'key' => $member['key'],
                'package' => $member['package'],
                'projects' => array_values($member['projects']),
            ], $issue['packages']),
        ], $issues);
    }

    /**
     * Merges the package groups that share a check id and a message into one row (#291): the
     * worst severity, every affected project, and the packages listed under `packages`. Only the
     * display is grouped: each finding keeps its own state. A row that stands alone keeps its
     * fields and an empty `packages`.
     *
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    private function groupRepeatedMessages(array $issues): array
    {
        $issuesByMessage = [];

        foreach ($issues as $issue) {
            $issuesByMessage[$issue['checkId'].'|'.$issue['message']][] = $issue;
        }

        return array_map(function (array $members): array {
            if (count($members) === 1) {
                return [...$members[0], 'packages' => []];
            }

            // The package that affects most projects first, then by name.
            usort($members, fn (array $one, array $other): int => [-count($one['projects']), $one['package']] <=> [-count($other['projects']), $other['package']]);
            $first = $members[0];
            $worst = $first['severity'];

            foreach ($members as $member) {
                if ($member['severity']->rank() < $worst->rank()) {
                    $worst = $member['severity'];
                }
            }

            return [
                ...$first,
                'key' => 'group|'.$first['checkId'].'|'.$first['message'],
                'severity' => $worst,
                'package' => '',
                'advisoryId' => null,
                'evidenceUrl' => null,
                'installed' => [],
                'fixedVersions' => [],
                // Keyed by slug, so a project affected through several packages counts once.
                'projects' => array_replace(...array_column($members, 'projects')),
                'packages' => $members,
                'fix' => null,
            ];
        }, array_values($issuesByMessage));
    }

    /**
     * Fetch bounded previews for the three finding sections using the full report scope.
     * Counting in the window keeps the displayed totals independent of project pagination.
     *
     * @param  Builder<Project>  $scope
     * @return array{rows: array<string, list<array{project: array{slug: string, name: string}, finding: array<string, mixed>, affected: int}>>, totals: array<string, int>, issueGroups: int}
     */
    private function findingPreviews(Builder $scope, ?User $onlyAssignedTo): array
    {
        $reports = $this->portfolioReports;
        $latest = $reports->latest($scope);
        $checks = $reports->checkValue('report_checks');
        $finding = $reports->checkValue('report_findings');
        $checkId = $reports->field($finding, 'checkId');
        $checkName = $reports->field($checks, 'name');
        $status = $reports->field($finding, 'status');
        $severity = $reports->field($finding, 'severity');
        $message = $reports->field($finding, 'message');
        $postureChecks = array_values(array_filter(CheckCategoryEnum::knownCheckIds(), $this->isPosture(...)));
        $marks = implode(', ', array_fill(0, count($postureChecks), '?'));
        $section = "case when preview_kinds.kind = 'licenses' then 'licenses' when {$checkId} in ({$marks}) then 'configuration' else 'topIssues' end";
        // A license finding feeds both the top issues and the license card, each with its own cap.
        $kinds = $latest->newQuery()->selectRaw("'findings' as kind")->unionAll($latest->newQuery()->selectRaw("'licenses' as kind"));

        $qualified = $latest->newQuery()->fromSub($latest, 'latest')
            ->crossJoin($reports->arrayRows('latest.report', 'checks', 'report_checks'))
            ->crossJoin($reports->arrayRows($checks, 'findings', 'report_findings'))
            ->crossJoinSub($kinds, 'preview_kinds')
            ->where(fn (QueryBuilder $query) => $query->where('preview_kinds.kind', 'findings')->orWhere(new Expression($checkId), 'dependency-licenses'))
            ->select(['project_id', 'project_slug', 'project_name', 'report_findings.value as payload'])
            ->selectRaw("{$checkName} as check_name, coalesce({$checkId}, '') as check_id, coalesce({$message}, '') as issue_message")
            ->selectRaw("{$section} as section", $postureChecks)
            ->selectRaw("case {$severity} when 'critical' then 0 when 'high' then 1 when 'medium' then 2 when 'low' then 3 else 4 end as severity_rank")
            ->whereIn(new Expression($status), ['warn', 'fail']);

        if ($onlyAssignedTo !== null) {
            $fingerprint = $reports->field($finding, 'fingerprint');
            $qualified->where(fn (QueryBuilder $query) => $query
                ->whereRaw("{$section} <> 'topIssues'", $postureChecks)
                ->orWhereExists(Finding::query()->selectRaw('1')->whereColumn('findings.project_id', 'latest.project_id')
                    ->where('assigned_user_id', $onlyAssignedTo->id)->whereRaw("findings.fingerprint = {$fingerprint}")));
        }

        $issue = 'partition by section, check_id, issue_message';
        $grouped = $qualified->newQuery()->fromSub($qualified, 'qualified')
            ->select('qualified.*')
            ->selectRaw("row_number() over ({$issue} order by severity_rank, project_name, project_id) as issue_member")
            ->selectRaw("row_number() over ({$issue}, project_id order by severity_rank) as project_member");
        $summary = $grouped->newQuery()->fromSub($grouped, 'grouped')
            ->select('grouped.*')
            ->selectRaw("min(severity_rank) over ({$issue}) as issue_severity, sum(case when project_member = 1 then 1 else 0 end) over ({$issue}) as affected");
        $ranked = $summary->newQuery()->fromSub($summary, 'summary')
            ->select('summary.*')
            ->selectRaw('dense_rank() over (partition by section order by issue_severity, affected desc, check_id, issue_message) as issue_rank')
            ->selectRaw('row_number() over (partition by section order by severity_rank, project_name, project_id, check_id, issue_message) as preview_rank')
            ->selectRaw('count(*) over (partition by section) as section_total, sum(case when issue_member = 1 then 1 else 0 end) over (partition by section) as issue_groups');
        $previews = $ranked->newQuery()->fromSub($ranked, 'ranked')
            ->where(fn (QueryBuilder $query) => $query
                ->where(fn (QueryBuilder $issues) => $issues->where('section', 'topIssues')
                    ->where('issue_rank', '<=', self::TOP_ISSUES_LIMIT)->where('issue_member', '<=', self::TOP_ISSUE_FINDINGS_LIMIT))
                ->orWhere(fn (QueryBuilder $details) => $details->where('section', '!=', 'topIssues')->where('preview_rank', '<=', self::DETAIL_PREVIEW_LIMIT)))
            ->orderBy('project_name')->orderBy('project_id')->orderBy('preview_rank')->get();
        $rows = [];
        $totals = [];
        $groups = 0;

        foreach ($previews as $preview) {
            $sectionName = (string) $preview->section;
            $payload = json_decode((string) $preview->payload, true, flags: JSON_THROW_ON_ERROR);
            $rows[$sectionName][] = ['project' => ['slug' => (string) $preview->project_slug, 'name' => (string) $preview->project_name],
                'finding' => ['checkName' => $preview->check_name, ...$payload],
                'affected' => (int) $preview->affected,
            ];
            $totals[$sectionName] = (int) $preview->section_total;

            if ($sectionName === 'topIssues') {
                $groups = (int) $preview->issue_groups;
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'issueGroups' => $groups];
    }

    /**
     * @param  Builder<Project>  $scope
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function endOfSupport(Builder $scope, CarbonImmutable $today): array
    {
        $horizon = $today->addDays(self::END_OF_SUPPORT_HORIZON_DAYS)->toDateString();
        $reports = $this->portfolioReports;
        $latest = $reports->latest($scope);
        $runtimes = null;

        foreach (['php', 'laravel', 'node'] as $runtime) {
            $deadline = $reports->field('upcoming.report', "project.{$runtime}.securitySupportEndsOn");
            $version = $reports->field('upcoming.report', "project.{$runtime}.version");
            $cycle = $reports->field('upcoming.report', "project.{$runtime}.cycle");
            $activeUntil = $reports->field('upcoming.report', "project.{$runtime}.activeSupportEndsOn");
            $query = $latest->newQuery()->fromSub($latest, 'upcoming')->select(['project_slug', 'project_name'])
                ->selectRaw("'{$runtime}' as runtime, {$deadline} as deadline, {$version} as version, {$cycle} as cycle, {$activeUntil} as active_until")
                ->where(new Expression($deadline), '<=', $horizon);
            $runtimes = $runtimes === null ? $query : $runtimes->unionAll($query);
        }

        $previews = $runtimes->newQuery()->fromSub($runtimes, 'support_rows')->select('support_rows.*')
            ->selectRaw('count(*) over () as total')->orderBy('deadline')->orderBy('project_name')->orderBy('runtime')
            ->limit(self::DETAIL_PREVIEW_LIMIT)->get();

        return [
            'rows' => array_values($previews->map(fn (object $row): array => [
                'project' => ['slug' => (string) $row->project_slug, 'name' => (string) $row->project_name],
                'runtime' => (string) $row->runtime, 'version' => $row->version === null ? null : ltrim((string) $row->version, 'vV'),
                'cycle' => $row->cycle, 'securitySupportEndsOn' => (string) $row->deadline, 'activeSupportEndsOn' => $row->active_until,
            ])->all()),
            'total' => (int) ($previews->first()->total ?? 0),
        ];
    }

    /**
     * The configuration (posture) checks that warn or fail, per project, worst first.
     *
     * @param  list<array{project: array{slug: string, name: string}, finding: array<string, mixed>}>  $findings
     * @return list<array<string, mixed>>
     */
    private function configuration(array $findings): array
    {
        $rows = [];

        foreach ($findings as ['project' => $project, 'finding' => $finding]) {
            $rows[] = [
                'project' => $project,
                'checkId' => (string) $finding['checkId'],
                'checkName' => $finding['checkName'] ?? null,
                'severity' => (string) ($finding['severity'] ?? 'info'),
                'subject' => (string) ($finding['subject'] ?? ''),
                'message' => (string) ($finding['message'] ?? ''),
                'fixHint' => (string) ($finding['fixHint'] ?? ''),
                'fix' => $this->fixes->forFinding($finding),
            ];
        }

        usort($rows, fn (array $first, array $second): int => (SeverityEnum::tryFrom($first['severity'])?->rank() ?? 9) <=> (SeverityEnum::tryFrom($second['severity'])?->rank() ?? 9));

        return $rows;
    }

    /** Open exception groups listed on the dashboard. */
    public const TOP_EXCEPTIONS_LIMIT = 10;

    /**
     * Runtime and exceptions across the scoped projects for the period (#24, #26): estimated
     * requests and 5xx, open exception groups (and how many first appeared in the period), and
     * the open groups seen most recently. Null blocks when no project pushes that data.
     *
     * @return array{runtime: array{requests: int, errors: int, previousRequests: int|null}|null, exceptions: array{open: int, new: int, top: list<array<string, mixed>>}|null}
     */
    private function telemetry(QueryBuilder $projectIds, CarbonImmutable $today, int $periodDays): array
    {
        $from = $today->subDays($periodDays);
        $window = TimeRangeData::forDashboardPeriod($periodDays, $today);
        $requests = $this->history->requestWindow($projectIds, $window->from, $today->startOfMinute()->addMinute());
        $hasRuntime = $requests !== null || RuntimeAggregate::query()->whereIn('project_id', $projectIds)->exists();
        $previous = $requests === null ? null : $this->history->previousRequestWindow($projectIds, $from->subDays($periodDays), $from, $today);
        $exceptions = ExceptionGroup::query()->whereIn('project_id', $projectIds);
        $open = ExceptionStatusEnum::Open->value;
        $exceptionCounts = (clone $exceptions)->toBase()
            ->selectRaw('count(*) as total, sum(case when status = ? then 1 else 0 end) as open_count, sum(case when status = ? and first_seen_at >= ? then 1 else 0 end) as new_count', [$open, $open, $from])
            ->first();

        return [
            'runtime' => $hasRuntime ? [
                'requests' => $requests['requests'] ?? 0,
                'errors' => $requests['errors'] ?? 0,
                'previousRequests' => $previous['requests'] ?? null,
            ] : null,
            'exceptions' => (int) $exceptionCounts?->total > 0 ? [
                'open' => (int) $exceptionCounts?->open_count,
                'new' => (int) $exceptionCounts?->new_count,
                'top' => array_values($exceptions->where('status', $open)->orderByDesc('last_seen_at')
                    ->limit(self::TOP_EXCEPTIONS_LIMIT)
                    ->with('project:id,slug,name')->get(['public_id', 'project_id', 'class', 'message', 'count', 'last_seen_at', 'context_name'])
                    ->map(fn (ExceptionGroup $group): array => [
                        'id' => $group->public_id,
                        'class' => $group->class,
                        'message' => $group->message,
                        'count' => $group->count,
                        'lastSeen' => $group->last_seen_at->toIso8601String(),
                        'context' => $group->context_name,
                        'project' => ['slug' => $group->project?->slug, 'name' => $group->project?->name],
                    ])->all()),
            ] : null,
        ];
    }
}
