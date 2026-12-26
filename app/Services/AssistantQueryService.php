<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\TimeRangeData;
use App\Enums\ExceptionStatusEnum;
use App\Enums\SeverityEnum;
use App\Enums\TimeRangeEnum;
use App\Http\Resources\HealthReportResource;
use App\Models\HealthReport;
use App\Models\Project;
use App\Models\User;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The read-only data behind the assistant and MCP tools (#17, #234). Every method returns plain
 * arrays built from stored reports and telemetry: project names and slugs, report summaries,
 * findings, exception groups, runtime tables and scheduled tasks, each narrowed to an allowlist
 * of fields. Push tokens, user data and file paths are never part of them. Projects restricted to admins (#70) are
 * left out unless the asking user is an admin.
 */
class AssistantQueryService
{
    /** Most findings one search returns, so a tool result stays small. */
    public const SEARCH_LIMIT = 100;

    public const int PROJECT_PAGE_SIZE = 25;

    public const int SEARCH_PROJECT_LIMIT = 100;

    public const int SEARCH_REPORT_LIMIT = 250;

    /** Most findings of one report in one tool result. */
    public const int FINDINGS_PAGE_SIZE = 100;

    /** Most JSON bytes of findings in one tool result: a pushed finding has no size limit of its own. */
    private const int FINDINGS_PAGE_BYTES = 100_000;

    /** Longest text of a finding in a tool result, in characters. */
    private const int FINDING_TEXT_LENGTH = 2_000;

    private const int REPORT_SEARCH_PAGE_SIZE = 25;

    /** The payload fields rendered by HealthReportResource. */
    private const REPORT_SUMMARY_FIELDS = ['excubiaVersion', 'project', 'checks'];

    /** The fields of a scheduled task a tool returns, as the Schedule tab shows them. */
    private const SCHEDULED_TASK_FIELDS = ['task', 'expression', 'timezone', 'environments', 'is_heartbeat', 'status', 'is_low_confidence', 'last_due_at', 'next_due_at', 'last_run_at', 'last_outcome', 'status_changed_at', 'evaluated_at', 'runs'];

    private ?User $user = null;

    public function __construct(
        private ProjectStalenessService $staleness,
        private ReportFindingsService $findings,
        private ProjectTelemetryService $telemetry,
        private ProjectRuntimeService $runtime,
    ) {}

    /**
     * The same queries, limited to the projects this user may see.
     */
    public function forUser(User $user): static
    {
        $scoped = clone $this;
        $scoped->user = $user;

        return $scoped;
    }

    /**
     * Read projects in name order. Within the authorised organisation, names are unique.
     *
     * @return array{projects: list<array<string, mixed>>, nextAfter: string|null}
     */
    public function projects(bool $shouldIncludeReportSummary = true, ?string $after = null): array
    {
        $projects = $this->visibleProjects()->select(['projects.id', 'name', 'slug', 'is_enabled', 'last_report_at'])
            ->when($after !== null, fn (Builder $projects) => $projects->where('name', '>', $after))
            ->orderBy('name')->limit(self::PROJECT_PAGE_SIZE + 1)->get();
        $hasMore = $projects->count() > self::PROJECT_PAGE_SIZE;
        $page = $projects->take(self::PROJECT_PAGE_SIZE);
        if ($shouldIncludeReportSummary) {
            $page->load([
                'latestReport' => fn ($reports) => $reports->select(HealthReport::SUMMARY_COLUMNS)->withReportFields(self::REPORT_SUMMARY_FIELDS),
            ]);
        }

        return [
            'projects' => array_values($page->map(fn (Project $project): array => [
                ...$this->projectSummary($project),
                ...($shouldIncludeReportSummary ? [
                    'latestReport' => $project->latestReport === null ? null : $this->reportSummary($project->latestReport),
                ] : []),
            ])->all()),
            'nextAfter' => $hasMore ? $page->last()?->name : null,
        ];
    }

    /**
     * One page of the findings of the latest report, in report order, from `$offset` on.
     *
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function latestReport(string $slug, int $offset = 0): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        $report = $project->loadMissing('latestReport')->latestReport;
        $findings = $report === null ? [] : $this->findings->issues($report);
        $page = $this->findingsPage($findings, $offset);
        $nextOffset = $offset + count($page);

        return [
            'project' => $this->projectSummary($project),
            'report' => $report === null ? null : [
                ...$this->reportSummary($report),
                'findingCount' => count($findings),
                'findings' => $page,
                'nextOffset' => $nextOffset < count($findings) ? $nextOffset : null,
                'skippedChecks' => collect((array) ($report->report['checks'] ?? []))
                    ->where('status', 'skipped')
                    ->pluck('name')
                    ->values()
                    ->all(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function upgradePlan(string $slug): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        return [
            'project' => $this->projectSummary($project),
            'upgradePlan' => $project->latestReport()->select('health_reports.id')->withReportFields(['upgradePlan'])->first()?->report['upgradePlan'] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function reportHistory(string $slug, int $limit): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        return [
            'project' => $this->projectSummary($project),
            'reports' => $project->healthReports()->orderByDesc('received_at')->orderByDesc('id')->limit($limit)
                ->select(HealthReport::SUMMARY_COLUMNS)->withReportFields(self::REPORT_SUMMARY_FIELDS)->get()
                ->map(fn (HealthReport $report): array => $this->reportSummary($report))
                ->all(),
        ];
    }

    /**
     * New and resolved findings between two reports of a project, by default the latest two.
     *
     * @return array<string, mixed>|null null when the project does not exist, an `error` when a report does not
     */
    public function compareReports(string $slug, ?string $fromReportId, ?string $toReportId): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        $reports = $project->healthReports()->orderByDesc('received_at')->orderByDesc('id');
        $to = $toReportId === null ? (clone $reports)->first() : (clone $reports)->where('public_id', $toReportId)->first();
        // Without a "from", the report before "to" (none when there is no "to" either).
        $from = match (true) {
            $fromReportId !== null => (clone $reports)->where('public_id', $fromReportId)->first(),
            $to instanceof HealthReport => (clone $reports)->where('id', '!=', $to->id)->where('received_at', '<=', $to->received_at)->first(),
            default => null,
        };

        // Say why there is nothing to compare (#436): a wrong id, or no earlier report yet.
        $missingId = ($toReportId !== null && ! $to instanceof HealthReport) || ($fromReportId !== null && ! $from instanceof HealthReport);

        if ($missingId) {
            return ['error' => 'This project has no report with this id. Call GetReportHistory for the report ids.'];
        }

        if (! $to instanceof HealthReport || ! $from instanceof HealthReport) {
            return ['error' => 'This project has no earlier report to compare with yet.'];
        }

        ['new' => $new, 'resolved' => $resolved] = $this->findings->compare($from, $to);
        $newPage = $this->findingsPage($new);
        $resolvedPage = $this->findingsPage($resolved);

        return [
            'project' => $this->projectSummary($project),
            'from' => $this->reportSummary($from),
            'to' => $this->reportSummary($to),
            'newCount' => count($new),
            'new' => $newPage,
            'resolvedCount' => count($resolved),
            'resolved' => $resolvedPage,
            'isTruncated' => count($newPage) < count($new) || count($resolvedPage) < count($resolved),
        ];
    }

    /**
     * The findings from `$offset` that fit one tool result, at least one when any is left. Long
     * texts are cut, and a finding too large on its own loses its details.
     *
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    private function findingsPage(array $findings, int $offset = 0): array
    {
        $page = [];
        $bytes = 0;

        foreach (array_slice($findings, $offset, self::FINDINGS_PAGE_SIZE) as $finding) {
            array_walk_recursive($finding, function (mixed &$value): void {
                $value = is_string($value) ? Str::limit($value, self::FINDING_TEXT_LENGTH, '…') : $value;
            });

            if ($this->jsonBytes($finding) > self::FINDINGS_PAGE_BYTES) {
                $finding = array_intersect_key($finding, array_flip(['checkName', 'checkId', 'severity', 'status', 'subject', 'message', 'fixHint', 'evidenceUrl', 'advisoryId', 'fingerprint']));
            }

            $bytes += $this->jsonBytes($finding);

            if ($page !== [] && $bytes > self::FINDINGS_PAGE_BYTES) {
                break;
            }

            $page[] = $finding;
        }

        return $page;
    }

    /** @param array<string, mixed> $finding */
    private function jsonBytes(array $finding): int
    {
        return strlen((string) json_encode($finding, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Findings that warn or fail across projects, from their latest reports or a date range.
     * Filters are optional and `package` matches the subject. Each finding
     * has its `fingerprint`, which the finding write tools (#320) take.
     *
     * @param  array{project?: string|null, minimumSeverity?: string|null, package?: string|null, advisoryId?: string|null, checkId?: string|null, from?: string|null, to?: string|null}  $filters
     * @return array{findings: list<array<string, mixed>>, isTruncated: bool}
     */
    public function searchFindings(array $filters): array
    {
        $minimum = SeverityEnum::tryFrom((string) ($filters['minimumSeverity'] ?? ''));
        $package = mb_strtolower(trim((string) ($filters['package'] ?? '')));
        $isRange = ($filters['from'] ?? null) !== null || ($filters['to'] ?? null) !== null;

        $projectSlug = $filters['project'] ?? null;
        $projects = $this->visibleProjects()
            ->when($projectSlug !== null, fn ($query) => $query->where('slug', $projectSlug))
            ->orderBy('name')
            ->limit(self::SEARCH_PROJECT_LIMIT + 1)
            ->get(['projects.id', 'slug']);
        $hasMoreProjects = $projects->count() > self::SEARCH_PROJECT_LIMIT;
        $projectPages = $projects->take(self::SEARCH_PROJECT_LIMIT)->chunk(self::PROJECT_PAGE_SIZE)->lazy();
        $matches = [];
        $reportsRead = 0;

        $projectsWithReports = $projectPages->flatMap(fn ($page) => $isRange ? $page : $page->load([
            'latestReport' => fn ($reports) => $reports->select(['health_reports.id', 'health_reports.public_id', 'health_reports.project_id', 'received_at'])->withReportFields(['checks']),
        ]));

        foreach ($projectsWithReports as $project) {
            $reports = $isRange
                ? $this->reportsInRange($project, $filters['from'] ?? null, $filters['to'] ?? null, self::SEARCH_REPORT_LIMIT - $reportsRead + 1)
                : collect([$project->latestReport])->filter();

            foreach ($reports as $report) {
                if ($reportsRead++ === self::SEARCH_REPORT_LIMIT) {
                    return ['findings' => $matches, 'isTruncated' => true];
                }

                foreach ($this->findings->issues($report) as $finding) {
                    $severity = SeverityEnum::tryFrom((string) ($finding['severity'] ?? ''));

                    if (
                        ($minimum !== null && ($severity === null || $severity->rank() > $minimum->rank()))
                        || ($package !== '' && ! str_contains(mb_strtolower((string) ($finding['subject'] ?? '')), $package))
                        || (($filters['advisoryId'] ?? null) !== null && ($finding['advisoryId'] ?? null) !== $filters['advisoryId'])
                        || (($filters['checkId'] ?? null) !== null && ($finding['checkId'] ?? null) !== $filters['checkId'])
                    ) {
                        continue;
                    }

                    if (count($matches) === self::SEARCH_LIMIT) {
                        return ['findings' => $matches, 'isTruncated' => true];
                    }

                    $matches[] = ['project' => $project->slug, 'reportId' => $report->public_id, 'receivedAt' => $report->received_at->toIso8601String(), ...$finding, 'fingerprint' => $this->findings->fingerprint($finding)];
                }
            }
        }

        return ['findings' => $matches, 'isTruncated' => $hasMoreProjects];
    }

    /**
     * Page in report order, since PDO MySQL buffers cursor results. The caller budgets one
     * extra report to tell an exhaustive search from a truncated one.
     *
     * @return Generator<int, HealthReport>
     */
    private function reportsInRange(Project $project, ?string $from, ?string $to, int $remaining): Generator
    {
        $reports = $project->healthReports()
            ->when($from !== null, fn ($query) => $query->where('received_at', '>=', Date::parse($from)->startOfDay()))
            ->when($to !== null, fn ($query) => $query->where('received_at', '<=', Date::parse($to)->endOfDay()))
            ->select(['id', 'public_id', 'received_at'])
            ->withReportFields(['checks'])
            ->orderByDesc('received_at')->orderByDesc('id');
        $last = null;

        do {
            $limit = min($remaining, self::REPORT_SEARCH_PAGE_SIZE);
            $page = (clone $reports)->limit($limit)->when($last !== null, fn ($query) => $query->where(fn ($earlier) => $earlier
                ->where('received_at', '<', $last?->received_at)
                ->orWhere(fn ($tied) => $tied->where('received_at', $last?->received_at)->where('id', '<', $last?->id))))->get();

            yield from $page;
            $last = $page->last();
            $remaining -= $page->count();
        } while ($remaining > 0 && $page->count() === $limit);
    }

    /**
     * The exception groups of a project seen in the range (#234), open first, then the latest,
     * optionally of one status, with only EXCEPTION_GROUP_FIELDS.
     *
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function exceptionGroups(string $slug, TimeRangeEnum $range, ?ExceptionStatusEnum $status): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        return [
            'project' => $this->projectSummary($project),
            'range' => $range->value,
            'exceptionGroups' => $this->telemetry->exceptionSummaries($project, TimeRangeData::fromPreset($range, Date::now()->toImmutable()), $status),
        ];
    }

    /**
     * The assistant's runtime tables (#234), without charts or private diagnostics.
     *
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function runtimeSummary(string $slug, TimeRangeEnum $range): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        return [
            'project' => $this->projectSummary($project),
            'runtime' => $this->runtime->assistantSummary($project, TimeRangeData::fromPreset($range, Date::now()->toImmutable())),
        ];
    }

    /**
     * The scheduled tasks of a project with their status and runs per outcome in the range
     * (#234), with only SCHEDULED_TASK_FIELDS.
     *
     * @return array<string, mixed>|null null when the project does not exist
     */
    public function scheduleStatus(string $slug, TimeRangeEnum $range): ?array
    {
        $project = $this->project($slug);

        if ($project === null) {
            return null;
        }

        $schedule = $this->telemetry->schedule($project, TimeRangeData::fromPreset($range, Date::now()->toImmutable()), shouldIncludeTimeline: false);

        return [
            'project' => $this->projectSummary($project),
            'range' => $range->value,
            'scheduledTasks' => array_map(fn (array $task): array => Arr::only($task, self::SCHEDULED_TASK_FIELDS), $schedule['tasks']),
        ];
    }

    /**
     * @return Builder<Project>
     */
    private function visibleProjects(): Builder
    {
        return Project::query()->visibleTo($this->user);
    }

    private function project(string $slug): ?Project
    {
        return $this->visibleProjects()->where('slug', $slug)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function projectSummary(Project $project): array
    {
        return [
            'name' => $project->name,
            'slug' => $project->slug,
            'isEnabled' => $project->is_enabled,
            'isStale' => $this->staleness->isStale($project),
            'lastReportAt' => $project->last_report_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reportSummary(HealthReport $report): array
    {
        return (new HealthReportResource($report))->resolve();
    }
}
