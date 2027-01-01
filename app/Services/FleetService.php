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

    private const READINESS_RANK = ['blocked' => 0, 'ready' => 1, 'unknown' => 2];

    public function __construct(
        private ReportHealthService $health,
        private FindingLifecycleService $lifecycle,
    ) {}

    /**
     * One row per project (blocked first, most blockers first, then ready, then unknown) and,
     * per Laravel major projects could move to, how many of them can move today: "7 of 12
     * projects can move to Laravel 14 today". A dismissed blocker does not block: it is in
     * `dismissedBlockers` with its dismissal.
     *
     * @param  Collection<int, Project>  $projects  with `latestReport` loaded
     * @return array{targets: list<array{targetMajor: int, ready: int, total: int}>, unknown: int, projects: list<array<string, mixed>>}
     */
    public function upgradeReadiness(Collection $projects): array
    {
        $rows = [];
        $targets = [];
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

            if ($readiness['status'] !== 'unknown') {
                $target = (int) $readiness['targetMajor'];
                $targets[$target] ??= ['targetMajor' => $target, 'ready' => 0, 'total' => 0];
                $targets[$target]['total']++;
                $targets[$target]['ready'] += $readiness['status'] === 'ready' ? 1 : 0;
            }
        }

        ksort($targets);
        usort($rows, fn (array $first, array $second): int => [self::READINESS_RANK[$first['status']], -$first['blockerCount'], $first['project']['name']]
            <=> [self::READINESS_RANK[$second['status']], -$second['blockerCount'], $second['project']['name']]);

        return [
            'targets' => array_values($targets),
            'unknown' => count(array_filter($rows, fn (array $row): bool => $row['status'] === 'unknown')),
            'projects' => $rows,
        ];
    }

    /**
     * Package → projects (#20): one row per check, package and advisory, with every project
     * exposed and its locked version, fixed versions and severity. Worst first, then by the
     * number of projects. The page searches by package or advisory id. Dismissed findings are
     * left out (see dismissedAdvisories()).
     *
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function advisoryExposure(Collection $projects, string $search = ''): array
    {
        $groups = [];
        $findings = $this->advisoryFindings($projects, $search);

        foreach ($projects as $project) {
            foreach ($findings->get($project->id, new EloquentCollection) as $finding) {
                $risk = $this->health->packageRisk($finding->finding);

                if ($risk === null || $this->lifecycle->isDismissed($finding)) {
                    continue;
                }

                $key = implode('|', [$risk['checkId'], $risk['package'], $risk['advisoryId'] ?? '']);
                $groups[$key] ??= [
                    'key' => $key,
                    'kind' => $risk['kind'],
                    'ecosystem' => $risk['ecosystem'],
                    'package' => $risk['package'],
                    'advisoryId' => $risk['advisoryId'],
                    'evidenceUrl' => $risk['evidenceUrl'],
                    'replacement' => $risk['replacement'],
                    'severity' => $risk['severity'],
                    'projects' => [],
                ];

                if (SeverityEnum::from($risk['severity'])->rank() < SeverityEnum::from($groups[$key]['severity'])->rank()) {
                    $groups[$key]['severity'] = $risk['severity'];
                }

                $groups[$key]['projects'][] = [
                    ...$this->reference($project),
                    'lockedVersion' => $risk['lockedVersion'],
                    'fixedVersions' => $risk['fixedVersions'],
                    'severity' => $risk['severity'],
                ];
            }
        }

        $groups = array_values($groups);
        usort($groups, fn (array $first, array $second): int => [SeverityEnum::from($first['severity'])->rank(), -count($first['projects']), $first['package']]
            <=> [SeverityEnum::from($second['severity'])->rank(), -count($second['projects']), $second['package']]);

        return $groups;
    }

    /**
     * The open package findings (#20) with an active dismissal, one row per project and finding,
     * worst first, then by package and project, each with its dismissal reason and last day.
     *
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function dismissedAdvisories(Collection $projects, string $search = ''): array
    {
        $rows = [];
        $findings = $this->advisoryFindings($projects, $search, isDismissed: true);

        foreach ($projects as $project) {
            foreach ($findings->get($project->id, new EloquentCollection) as $finding) {
                $risk = $this->health->packageRisk($finding->finding);

                if ($risk === null || ! $this->lifecycle->isDismissed($finding)) {
                    continue;
                }

                $rows[] = [
                    'key' => $project->slug.'|'.$finding->fingerprint,
                    'project' => $this->reference($project),
                    'kind' => $risk['kind'],
                    'ecosystem' => $risk['ecosystem'],
                    'package' => $risk['package'],
                    'advisoryId' => $risk['advisoryId'],
                    'lockedVersion' => $risk['lockedVersion'],
                    'severity' => $risk['severity'],
                    'dismissal' => $this->dismissal($finding),
                ];
            }
        }

        usort($rows, fn (array $first, array $second): int => [SeverityEnum::from($first['severity'])->rank(), $first['package'], $first['project']['name']]
            <=> [SeverityEnum::from($second['severity'])->rank(), $second['package'], $second['project']['name']]);

        return $rows;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array{shown: int, total: int}
     */
    public function advisoryCoverage(Collection $projects, string $search): array
    {
        $matches = $this->advisoryQuery($projects, $search);
        $active = (clone $matches)->active()->count();
        $dismissed = (clone $matches)->dismissed()->count();

        return [
            'shown' => min($active, self::ADVISORY_FINDINGS_LIMIT) + min($dismissed, self::ADVISORY_FINDINGS_LIMIT),
            'total' => $active + $dismissed,
        ];
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return Collection<array-key, EloquentCollection<int, Finding>>
     */
    private function advisoryFindings(Collection $projects, string $search, bool $isDismissed = false): Collection
    {
        $query = $this->advisoryQuery($projects, $search);
        $isDismissed ? $query->dismissed() : $query->active();

        return $query->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 when 'low' then 3 else 4 end")
            ->orderBy('id')->limit(self::ADVISORY_FINDINGS_LIMIT)->get()->groupBy('project_id')->toBase();
    }

    /**
     * @param  Builder<Project>  $projects
     */
    public function narrowToAdvisoryMatches(Builder $projects, string $search): void
    {
        if ($search !== '') {
            $projects->whereHas('findings', fn (Builder $findings) => $this->filterAdvisories($findings, $search));
        }
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return Builder<Finding>
     */
    private function advisoryQuery(Collection $projects, string $search): Builder
    {
        return $this->filterAdvisories(Finding::query()->whereIn('project_id', $projects->pluck('id')), $search);
    }

    /**
     * @param  Builder<Finding>  $query
     * @return Builder<Finding>
     */
    private function filterAdvisories(Builder $query, string $search): Builder
    {
        $query->whereIn('check_id', array_keys(ReportHealthService::PACKAGE_RISK_CHECKS))->where('status', FindingStatusEnum::Open->value);

        if ($search !== '') {
            [$package, $subject, $advisory] = match ($query->getModel()->getConnection()->getDriverName()) {
                'mysql', 'mariadb' => [
                    "json_unquote(json_extract(finding, '$.details.package'))", "json_unquote(json_extract(finding, '$.subject'))", "json_unquote(json_extract(finding, '$.advisoryId'))",
                ],
                'pgsql' => ["(finding->'details'->>'package')", "(finding->>'subject')", "(finding->>'advisoryId')"],
                default => ["json_extract(finding, '$.details.package')", "json_extract(finding, '$.subject')", "json_extract(finding, '$.advisoryId')"],
            };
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
            ->where('status', FindingStatusEnum::Open->value);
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
