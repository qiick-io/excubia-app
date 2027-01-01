<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FindingStatusEnum;
use App\Enums\SeverityEnum;
use App\Models\Finding;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Fleet upgrade readiness (#19) and advisory exposure (#20) across the projects a user may see.
 * Blockers and package risks are the open findings of
 * the finding lifecycle (#18, #148), so a dismissed one leaves them and is listed apart with its
 * reason and last day. The Laravel version and blocker check come from the latest stored report.
 *
 * @phpstan-type ProjectRef array{slug: string, name: string}
 * @phpstan-type Dismissal array{reason: string|null, until: string|null}
 */
class FleetService
{
    private const int BLOCKERS_PER_PROJECT = 20;

    private const int ADVISORY_FINDINGS_LIMIT = 200;

    private const int ADVISORY_PROJECTS_LIMIT = 20;

    private const SEVERITY_ORDER = "case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 when 'low' then 3 else 4 end";

    public function __construct(
        private ReportHealthService $health,
        private PortfolioReportService $portfolioReports,
    ) {}

    /**
     * Rank the entire portfolio before the caller selects a page of projects.
     *
     * @param  Builder<Project>  $scope
     * @return Builder<Project>
     */
    public function rankedProjects(Builder $scope): Builder
    {
        $reports = $this->portfolioReports;
        $latest = $reports->latest($scope);
        $blockers = Finding::query()->whereColumn('findings.project_id', 'latest.project_id')
            ->where('check_id', ReportHealthService::UPGRADE_BLOCKER_CHECK)->active();
        $targetField = $reports->field('findings.finding', 'details.targetMajor');
        $targetType = match ($reports->driver()) {
            'pgsql' => "({$targetField} ~ '^[0-9]+$')",
            'mysql', 'mariadb' => "json_type(json_extract(findings.finding, '$.details.targetMajor')) = 'INTEGER'",
            default => "json_type(findings.finding, '$.details.targetMajor') = 'integer'",
        };
        $laravelVersion = $reports->field('latest.report', 'project.laravel.version');
        $major = match ($reports->driver()) {
            'pgsql' => "cast(substring(ltrim({$laravelVersion}, 'vV') from '^[0-9]{1,9}') as integer)",
            'mysql', 'mariadb' => "cast(regexp_substr(replace(upper({$laravelVersion}), 'V', ''), '^[0-9]{1,9}') as signed)",
            default => "case when ltrim({$laravelVersion}, 'vV') glob '[0-9]*' then cast(ltrim({$laravelVersion}, 'vV') as integer) end",
        };
        $integer = in_array($reports->driver(), ['mysql', 'mariadb'], true) ? 'signed' : 'integer';
        $knownTarget = (clone $blockers)->whereRaw($targetType)->selectRaw("cast({$targetField} as {$integer})")->orderByDesc('id')->limit(1);
        $check = $reports->checkValue('upgrade_checks');
        $checkId = $reports->field($check, 'checkId');
        $item = $reports->checkValue('upgrade_findings');
        $itemStatus = $reports->field($item, 'status');
        $privateCount = $reports->field($item, 'details.count');
        $privateCountIsInteger = match ($reports->driver()) {
            'pgsql' => "{$privateCount} ~ '^-?[0-9]+$'",
            'mysql', 'mariadb' => "json_type(json_extract({$item}, '$.details.count')) = 'INTEGER'",
            default => "json_type({$item}, '$.details.count') = 'integer'",
        };
        $grammar = $latest->getGrammar();
        $checks = $reports->arrayRows('latest.report', 'checks', 'upgrade_checks')->getValue($grammar);
        $findings = $reports->arrayRows($check, 'findings', 'upgrade_findings')->getValue($grammar);
        $planSteps = match ($reports->driver()) {
            'pgsql' => "case when jsonb_typeof(cast(latest.report as jsonb)->'upgradePlan') = 'array' then jsonb_array_length(cast(latest.report as jsonb)->'upgradePlan') else 0 end",
            'mysql', 'mariadb' => "coalesce(json_length(json_extract(latest.report, '$.upgradePlan')), 0)",
            default => "coalesce(json_array_length(latest.report, '$.upgradePlan'), 0)",
        };
        $conditions = $latest->newQuery()->fromSub($latest, 'latest')
            ->select(['project_id', 'project_slug', 'project_name', 'public_id'])
            ->selectSub((clone $blockers)->selectRaw('count(*)'), 'blocker_count')
            ->selectSub($knownTarget, 'reported_target')
            ->selectRaw("{$planSteps} as plan_steps")
            ->selectRaw("{$major} + 1 as version_target")
            ->selectRaw("case when exists (select 1 from {$checks} where {$checkId} = ?)
                and not exists (select 1 from {$checks} cross join {$findings}
                    where {$checkId} = ? and {$itemStatus} = 'skipped' and not coalesce({$privateCountIsInteger}, false))
                then 1 else 0 end as check_ran", [ReportHealthService::UPGRADE_BLOCKER_CHECK, ReportHealthService::UPGRADE_BLOCKER_CHECK]);
        $ranked = $conditions->newQuery()->fromSub($conditions, 'readiness')
            ->selectRaw('project_id as id, project_slug as slug, project_name as name, public_id, blocker_count, plan_steps')
            ->selectRaw('case when check_ran = 1 then coalesce(reported_target, version_target) end as target_major')
            ->selectRaw('case when check_ran = 0 or coalesce(reported_target, version_target) is null then 2 when blocker_count > 0 then 0 else 1 end as readiness_rank');

        return Project::query()->fromSub($ranked, 'projects');
    }

    /**
     * @param  Builder<Project>  $ranked
     * @return array{targets: list<array{targetMajor: int, ready: int, total: int}>, targetsTotal: int, readyCount: int, targetTotal: int, projectTotal: int, blockedCount: int, plansCount: int, planStepsTotal: int, blockerPackages: int, worstBlocker: array{package: string, count: int}|null, unknown: int}
     */
    public function readinessTotals(Builder $ranked): array
    {
        $groups = (clone $ranked)->toBase()->select('target_major')
            ->selectRaw('count(*) as total, sum(case when readiness_rank = 1 then 1 else 0 end) as ready, sum(case when readiness_rank = 0 then 1 else 0 end) as blocked')
            ->selectRaw('sum(case when plan_steps > 0 then 1 else 0 end) as plans, sum(plan_steps) as plan_steps')
            ->groupBy('target_major');
        $totals = $groups->newQuery()->fromSub($groups, 'target_totals')
            ->select('target_totals.*')->selectRaw('count(*) over () as target_count, sum(total) over () as project_total, sum(ready) over () as ready_total, sum(blocked) over () as blocked_total, sum(plans) over () as plans_total, sum(plan_steps) over () as steps_total')
            ->orderByRaw('case when target_major is null then 0 else 1 end')->orderBy('target_major')
            ->limit(self::ADVISORY_FINDINGS_LIMIT)->get();
        $targets = [];
        $unknown = 0;

        foreach ($totals as $total) {
            if ($total->target_major === null) {
                $unknown = (int) $total->total;

                continue;
            }

            $targets[] = ['targetMajor' => (int) $total->target_major, 'ready' => (int) $total->ready, 'total' => (int) $total->total];
        }

        $summary = $totals->first();
        $reports = $this->portfolioReports;
        $package = $reports->field('finding', 'details.package');
        $subject = $reports->field('finding', 'subject');
        $blockerStatus = $reports->field('finding', 'status');
        $packages = Finding::query()->whereIn('project_id', (clone $ranked)->where('readiness_rank', 0)->select('id'))
            ->where('check_id', ReportHealthService::UPGRADE_BLOCKER_CHECK)->active()->toBase()
            ->selectRaw("coalesce({$package}, {$subject}, '') as package_name, count(distinct project_id) as affected")
            ->selectRaw("max(case when {$blockerStatus} = 'fail' then 1 else 0 end) as requires_stable_release")
            ->groupByRaw("coalesce({$package}, {$subject}, '')");
        $worst = $packages->newQuery()->fromSub($packages, 'blocking_packages')->select('blocking_packages.*')
            ->selectRaw('count(*) over () as package_count')->orderByDesc('affected')->orderByDesc('requires_stable_release')->orderBy('package_name')->first();

        return [
            'targets' => $targets,
            'targetsTotal' => (int) ($summary->target_count ?? 0) - ($unknown > 0 ? 1 : 0),
            'readyCount' => (int) ($summary->ready_total ?? 0),
            'targetTotal' => (int) ($summary->project_total ?? 0) - $unknown,
            'projectTotal' => (int) ($summary->project_total ?? 0),
            'blockedCount' => (int) ($summary->blocked_total ?? 0),
            'plansCount' => (int) ($summary->plans_total ?? 0),
            'planStepsTotal' => (int) ($summary->steps_total ?? 0),
            'blockerPackages' => (int) ($worst->package_count ?? 0),
            'worstBlocker' => $worst === null ? null : ['package' => (string) $worst->package_name, 'count' => (int) $worst->affected],
            'unknown' => $unknown,
        ];
    }

    /**
     * One row per project (blocked first, most blockers first, then ready, then unknown) and,
     * per Laravel major projects could move to, how many of them can move today: "7 of 12
     * projects can move to Laravel 14 today". A dismissed blocker does not block: it is in
     * `dismissedBlockers` with its dismissal.
     *
     * @param  Collection<int, Project>  $projects  with `latestReport` loaded
     * @return list<array<string, mixed>>
     */
    public function upgradeReadiness(Collection $projects): array
    {
        $rows = [];
        $blockers = $this->openFindings($projects, [ReportHealthService::UPGRADE_BLOCKER_CHECK]);
        $activeBlockers = (clone $blockers)->active();
        $dismissedBlockers = (clone $blockers)->dismissed();
        $activeCounts = $this->countsByProject($activeBlockers);
        $dismissedCounts = $this->countsByProject($dismissedBlockers);
        $active = $this->blockerPreviews($activeBlockers);
        $dismissed = $this->blockerPreviews($dismissedBlockers);

        foreach ($projects as $project) {
            $projectActive = $active->get($project->id, new EloquentCollection);
            $projectDismissed = $dismissed->get($project->id, new EloquentCollection);
            $readiness = $project->latestReport === null
                ? ['laravelVersion' => null, 'targetMajor' => null, 'status' => 'unknown', 'blockers' => [], 'uncheckedPackages' => 0]
                : $this->health->upgradeReadiness($project->latestReport->report, array_values($projectActive->map(fn (Finding $finding): array => $finding->finding)->all()));
            $rows[] = [
                'project' => $this->reference($project),
                ...$readiness,
                'blockerCount' => $activeCounts[$project->id] ?? 0,
                'dismissedBlockerCount' => $dismissedCounts[$project->id] ?? 0,
                'dismissedBlockers' => $projectDismissed
                    ->map(fn (Finding $finding): array => [...$this->health->upgradeBlocker($finding->finding), 'dismissal' => $this->dismissal($finding)])
                    ->sortBy('package')
                    ->values()
                    ->all(),
                'hasReport' => $project->latestReport !== null,
                'planSteps' => count((array) ($project->latestReport->report['upgradePlan'] ?? [])),
            ];

        }

        return $rows;
    }

    /**
     * Rank and count exposure over the entire authorized portfolio. Each selected advisory
     * carries a bounded preview of its affected projects.
     *
     * @param  Builder<Project>  $projects
     * @return array{advisories: list<array<string, mixed>>, dismissed: list<array<string, mixed>>, coverage: array{shown: int, total: int}}
     */
    public function advisories(Builder $projects, string $search): array
    {
        $matches = $this->filterAdvisories(Finding::query()->whereIn('project_id', (clone $projects)->select('projects.id')), $search);
        $active = (clone $matches)->active();
        $dismissed = (clone $matches)->dismissed();
        $rows = $this->rankedAdvisories($active);
        $findings = Finding::query()->whereKey($rows->pluck('id')->all())->with('project:id,slug,name')->get()->keyBy('id');
        $groups = [];

        foreach ($rows as $row) {
            $finding = $findings->get((int) $row->id);
            $project = $finding?->project;

            if ($finding === null || $project === null || ($risk = $this->health->packageRisk($finding->finding)) === null) {
                continue;
            }

            $key = implode('|', [$risk['checkId'], $risk['package'], $risk['advisoryId'] ?? '']);
            $groups[$key] ??= [
                'key' => $key, 'kind' => $risk['kind'], 'ecosystem' => $risk['ecosystem'], 'package' => $risk['package'],
                'advisoryId' => $risk['advisoryId'], 'evidenceUrl' => $risk['evidenceUrl'], 'replacement' => $risk['replacement'],
                'severity' => SeverityEnum::cases()[(int) $row->worst_rank]->value, 'projects' => [], 'projectCount' => (int) $row->project_count,
            ];
            $groups[$key]['projects'][] = [...$this->reference($project), 'lockedVersion' => $risk['lockedVersion'],
                'fixedVersions' => $risk['fixedVersions'], 'severity' => $risk['severity'],
            ];
        }

        foreach ($groups as $key => $group) {
            if ($group['projectCount'] === count($group['projects'])) {
                unset($groups[$key]['projectCount']);
            }
        }

        $dismissedRows = $this->dismissedPreviews($dismissed);

        return [
            'advisories' => array_values($groups),
            'dismissed' => $dismissedRows,
            'coverage' => ['shown' => $rows->count() + count($dismissedRows), 'total' => $active->count() + $dismissed->count()],
        ];
    }

    /**
     * @param  Builder<Finding>  $active
     * @return Collection<int, stdClass>
     */
    private function rankedAdvisories(Builder $active): Collection
    {
        $reports = $this->portfolioReports;
        $package = $reports->field('finding', 'details.package');
        $subject = $reports->field('finding', 'subject');
        $advisory = $reports->field('finding', 'advisoryId');
        $qualified = $active->toBase()->select(['id', 'project_id', 'check_id'])
            ->selectRaw("coalesce({$package}, {$subject}, '') as package_name, coalesce({$advisory}, '') as advisory")
            ->selectRaw(self::SEVERITY_ORDER.' as severity_rank');
        $partition = 'partition by check_id, package_name, advisory';
        $unique = $qualified->newQuery()->fromSub($qualified, 'qualified')->select('qualified.*')
            ->selectRaw("row_number() over ({$partition}, project_id order by severity_rank, id) as project_member");
        $ranked = $unique->newQuery()->fromSub($unique, 'unique_projects')
            ->join('projects', 'projects.id', '=', 'unique_projects.project_id')
            ->select(['unique_projects.*', 'projects.name as project_name'])->where('project_member', 1)
            ->selectRaw("min(severity_rank) over ({$partition}) as worst_rank, count(*) over ({$partition}) as project_count")
            ->selectRaw("row_number() over ({$partition} order by projects.name, projects.id) as preview_rank");
        $groups = $ranked->newQuery()->fromSub($ranked, 'ranked')->select('ranked.*')
            ->selectRaw('dense_rank() over (order by worst_rank, project_count desc, package_name, check_id, advisory) as group_rank');

        return $groups->newQuery()->fromSub($groups, 'groups')->where('group_rank', '<=', self::ADVISORY_FINDINGS_LIMIT)
            ->where('preview_rank', '<=', self::ADVISORY_PROJECTS_LIMIT)->orderBy('group_rank')->orderBy('preview_rank')
            ->limit(self::ADVISORY_FINDINGS_LIMIT)->get();
    }

    /**
     * @param  Builder<Finding>  $dismissed
     * @return list<array<string, mixed>>
     */
    private function dismissedPreviews(Builder $dismissed): array
    {
        $reports = $this->portfolioReports;
        $package = $reports->field('finding', 'details.package');
        $subject = $reports->field('finding', 'subject');
        $findings = $dismissed->join('projects', 'projects.id', '=', 'findings.project_id')->with('project:id,slug,name')
            ->orderByRaw(self::SEVERITY_ORDER)->orderBy(new Expression("coalesce({$package}, {$subject}, '')"))
            ->orderBy('projects.name')->orderBy('findings.id')->limit(self::ADVISORY_FINDINGS_LIMIT)->get(['findings.*']);
        $rows = [];

        foreach ($findings as $finding) {
            if ($finding->project === null || ($risk = $this->health->packageRisk($finding->finding)) === null) {
                continue;
            }

            $rows[] = [
                'key' => $finding->project->slug.'|'.$finding->fingerprint,
                'project' => $this->reference($finding->project),
                'kind' => $risk['kind'], 'ecosystem' => $risk['ecosystem'], 'package' => $risk['package'],
                'advisoryId' => $risk['advisoryId'], 'lockedVersion' => $risk['lockedVersion'], 'severity' => $risk['severity'],
                'dismissal' => $this->dismissal($finding),
            ];
        }

        return $rows;
    }

    /**
     * @param  Builder<Finding>  $query
     * @return Builder<Finding>
     */
    private function filterAdvisories(Builder $query, string $search): Builder
    {
        $query->whereIn('check_id', array_keys(ReportHealthService::PACKAGE_RISK_CHECKS))->where('findings.status', FindingStatusEnum::Open->value);

        if ($search !== '') {
            $package = $this->portfolioReports->field('finding', 'details.package');
            $subject = $this->portfolioReports->field('finding', 'subject');
            $advisory = $this->portfolioReports->field('finding', 'advisoryId');
            $pattern = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $matches) => $matches
                ->whereRaw(new Expression("lower(coalesce({$package}, {$subject})) like ? escape '!'"), [$pattern])
                ->whereRaw(new Expression("lower({$advisory}) like ? escape '!'"), [$pattern], 'or'));
        }

        return $query;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  list<string>  $checkIds
     * @return Builder<Finding>
     */
    private function openFindings(Collection $projects, array $checkIds): Builder
    {
        return Finding::query()->whereIn('project_id', $projects->pluck('id'))->whereIn('check_id', $checkIds)
            ->where('findings.status', FindingStatusEnum::Open->value);
    }

    /**
     * @param  Builder<Finding>  $findings
     * @return array<int, int>
     */
    private function countsByProject(Builder $findings): array
    {
        return (clone $findings)->toBase()->selectRaw('project_id, count(*) as amount')->groupBy('project_id')
            ->pluck('amount', 'project_id')->map(fn ($amount): int => (int) $amount)->all();
    }

    /**
     * @param  Builder<Finding>  $findings
     * @return Collection<array-key, EloquentCollection<int, Finding>>
     */
    private function blockerPreviews(Builder $findings): Collection
    {
        $ranked = (clone $findings)->selectRaw('id, row_number() over (partition by project_id order by id desc) as preview_rank');

        return Finding::query()->joinSub($ranked, 'ranked_findings', 'ranked_findings.id', '=', 'findings.id')
            ->where('preview_rank', '<=', self::BLOCKERS_PER_PROJECT)->orderBy('findings.id')->get(['findings.*'])
            ->groupBy('project_id')->toBase();
    }

    /**
     * @return Dismissal
     */
    private function dismissal(Finding $finding): array
    {
        return ['reason' => $finding->dismissed_reason, 'until' => $finding->dismissed_until?->toDateString()];
    }

    /**
     * @return ProjectRef
     */
    private function reference(Project $project): array
    {
        return ['slug' => $project->slug, 'name' => $project->name];
    }
}
