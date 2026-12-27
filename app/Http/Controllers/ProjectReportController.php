<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\UpdateExceptionStatusAction;
use App\Actions\UpdateFindingDismissalAction;
use App\Console\Commands\DownsampleRuntimeCommand;
use App\Data\RuntimeRoutesQueryData;
use App\Data\TimeRangeData;
use App\Enums\ExceptionStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\TimeRangeEnum;
use App\Http\Requests\ExceptionInboxQueryRequest;
use App\Http\Requests\FindingInboxQueryRequest;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\UpdateExceptionStatusRequest;
use App\Http\Requests\UpdateFindingDismissalRequest;
use App\Http\Resources\ProjectResource;
use App\Jobs\RunSystemReportJob;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\HealthReport;
use App\Models\Project;
use App\Models\User;
use App\Services\AiUsageService;
use App\Services\DashboardHistoryService;
use App\Services\FindingInboxService;
use App\Services\FindingLifecycleService;
use App\Services\FixSuggestionService;
use App\Services\HealthStatusService;
use App\Services\IngestRejectionService;
use App\Services\ProjectAlertsService;
use App\Services\ProjectAssigneeService;
use App\Services\ProjectReportHistoryService;
use App\Services\ProjectRuntimeService;
use App\Services\ProjectTelemetryService;
use App\Services\ProjectViewCountsService;
use App\Services\ReportFindingsService;
use App\Services\ReportHealthService;
use App\Services\SettingsRepositoryService;
use App\Services\TimeSeriesService;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Project page (`/projects/{slug}`): the findings, health summary, licenses and upgrade plan of
 * the latest report, and the summaries of the reports kept in the history. The system project
 * (#70) can be refreshed from here. The runtime, AI (#129), exceptions and schedule tabs cover
 * the time range of `?range=` (#113); the overview's Application section (#250) too, while its
 * attention list keeps every exception group.
 */
class ProjectReportController extends Controller
{
    /**
     * The project's tabs after the overview (`/projects/{slug}/{view}`).
     *
     * @var list<string>
     */
    public const VIEWS = ['findings', 'licenses', 'runtime', 'ai', 'exceptions', 'schedule', 'alerts', 'plan', 'history'];

    /** The tabs with a time range picker (#113). */
    public const RANGE_VIEWS = ['runtime', 'ai', 'exceptions', 'schedule'];

    /** Rows of findings in the overview's attention list; the Findings tab pages through all of them. */
    private const int OVERVIEW_FINDINGS = 8;

    /** Findings listed inside one row that groups repeated ones. */
    private const int OVERVIEW_FINDINGS_PER_ROW = 20;

    public function show(Request $request, Project $project, ReportFindingsService $findings, FixSuggestionService $fixes, ProjectRuntimeService $runtime, ProjectTelemetryService $telemetry, TimeSeriesService $timeSeries, ReportHealthService $health, ProjectReportHistoryService $history, ?string $view = null): Response|RedirectResponse
    {
        Gate::authorize('view', $project);

        // Links from before the tabs had their own URLs used `?view=`.
        if ($view === null && in_array($request->query('view'), self::VIEWS, true)) {
            return to_route('projects.view', ['project' => $project->slug, 'view' => $request->query('view')]);
        }

        $historyPerPage = $view === 'history' ? app(ListQueryRequest::class)->perPage() : ListQueryRequest::DEFAULT_PER_PAGE;
        $exceptionUserId = (int) $request->user()?->getAuthIdentifier();
        $exceptionFilters = $view === 'exceptions' ? app(ExceptionInboxQueryRequest::class)->filtersFor($exceptionUserId) : null;

        // Loaded by the first prop that needs it, so the poll does not read the report.
        $report = fn (): ?HealthReport => $project->loadMissing('latestReport')->latestReport;
        // The overview's Application section (#250) follows `?range=` too.
        $hasRange = $view === null || in_array($view, self::RANGE_VIEWS, true);
        $now = CarbonImmutable::instance(Date::now());
        // A custom span (`?from=&to=`, #247) is bounded by the runtime retention and its rows.
        $period = $request->integer('period', strict: true);
        $dashboardPeriod = $view === 'runtime' && in_array($period, TimeRangeData::DASHBOARD_PERIODS, true) ? $period : null;
        $range = match (true) {
            // All retained groups are shown, with a bounded recent occurrence chart in the drawer.
            $exceptionFilters?->isAllTime === true => TimeRangeData::fromPreset(TimeRangeEnum::TwoWeeks, $now),
            $hasRange => TimeRangeData::fromQuery(
                $request->query('range') === null ? null : $request->string('range')->toString(),
                $request->query('from') === null ? null : $request->string('from')->toString(),
                $request->query('to') === null ? null : $request->string('to')->toString(),
                $now,
                app(SettingsRepositoryService::class)->runtimeRetentionDays(),
                max(DownsampleRuntimeCommand::MINIMUM_MINUTE_HOURS, (int) config('excubia.runtime_minute_hours')),
                $dashboardPeriod,
            ),
            default => TimeRangeData::fromPreset(TimeRangeEnum::DEFAULT, $now),
        };
        $scheduleData = null;
        // Shared by `schedule` and `scheduleTimeline`, computed once.
        $schedule = function () use (&$scheduleData, $view, $telemetry, $project, $range): array {
            return $scheduleData ??= $view === 'schedule' ? $telemetry->schedule($project, $range) : ['tasks' => [], 'timeline' => []];
        };
        // The Findings tab lists the lifecycle (#18): every open finding, also from checks the
        // latest report did not run, and the latest resolved ones.
        $lifecycleData = null;
        $lifecycleFindings = function () use (&$lifecycleData, $view, $project): array {
            return $lifecycleData ??= $view === 'findings' ? app(FindingLifecycleService::class)->forPage($project) : [];
        };
        $findingInbox = $view === 'findings' ? app(FindingInboxQueryRequest::class)->inbox() : null;
        $inboxData = null;
        $inbox = function () use (&$inboxData, $findingInbox, $lifecycleFindings, $request, $now): ?array {
            return $findingInbox === null ? null : $inboxData ??= app(FindingInboxService::class)->paginate($lifecycleFindings(), $findingInbox, $request->user()?->public_id, $now);
        };
        // `?finding=` opens a finding beyond the page or its filters, by row key or by the
        // fingerprint the global search links with (#619).
        $findingReference = $request->query('finding');
        $linkedFinding = fn (): ?array => ! is_string($findingReference) ? null : array_find(
            $lifecycleFindings(),
            fn (array $finding): bool => in_array($findingReference, [$finding['fingerprint'], $findings->identity($finding)], true),
        );
        $attentionData = null;
        // Shared by `issues` and `findingFixes`, computed once.
        $attention = function () use (&$attentionData, $view, $report, $findings): ?array {
            return $view !== null || ($latest = $report()) === null
                ? null
                : $attentionData ??= $findings->attentionGroups($latest, self::OVERVIEW_FINDINGS, self::OVERVIEW_FINDINGS_PER_ROW);
        };
        // A ready command and prompt per finding the tab shows (#78), keyed like
        // ReportFindingsService::identity() so the page can match its rows. On the overview, the
        // findings that stand alone in its attention list: repeated ones are one row without a fix.
        $findingFixes = function () use ($view, $attention, $findings, $fixes, $inbox, $linkedFinding): object {
            $shown = match (true) {
                $view === 'findings' => array_filter([...($inbox()['findings']['data'] ?? []), $linkedFinding()], fn (?array $finding): bool => $finding !== null && $finding['lifecycle']['status'] !== 'resolved'),
                default => array_merge(...array_column(array_filter($attention()['groups'] ?? [], fn (array $group): bool => $group['count'] === 1), 'findings')),
            };
            $byIdentity = [];

            foreach ($shown as $finding) {
                $byIdentity[$findings->identity($finding)] ??= $fixes->forFinding($finding);
            }

            return (object) $byIdentity;
        };

        // Every prop is a closure, so the overview's minute poll of `liveHealth` (#143), a
        // partial reload, computes that prop only.
        return Inertia::render('projects/show', [
            'project' => fn (): array => (new ProjectResource($project->loadMissing('latestReport')))->resolve(),
            'view' => $view ?? 'overview',
            // Counts and severity markers on the grouped tabs (#275), on every tab.
            'viewCounts' => fn (): array => app(ProjectViewCountsService::class)->forProject($project),
            'canRefreshReport' => fn (): bool => (bool) $request->user()?->can('refreshReport', $project),
            // Pushes of this project rejected in the last 24 hours, on the overview only.
            'ingestRejections' => fn (): array => $view === null ? app(IngestRejectionService::class)->forProject($project) : [],
            // Task ids of the applied schedule left out as ambiguous, on the overview only.
            'ambiguousScheduleTaskIds' => fn (): int => $view === null ? (int) $project->ambiguous_schedule_task_ids : 0,
            // The report is large: each tab gets only the parts it shows.
            'upgradePlan' => fn (): array => $view === 'plan' ? array_values((array) ($report()->report['upgradePlan'] ?? [])) : [],
            // The plan tab names the MCP tool only when an AI client can call it (#469).
            'isUpgradePlanMcpToolAvailable' => fn (): bool => $view === 'plan'
                && (bool) config('excubia.mcp_enabled')
                && in_array('get-upgrade-plan', app(SettingsRepositoryService::class)->aiEnabledTools(), true),
            'findingFixes' => $findingFixes,
            // The first rows of the attention list in page order (#109), on the overview only.
            'issues' => $attention,
            // One page of the finding lifecycle (#18), on the Findings tab only.
            'findingInbox' => $inbox,
            'linkedFinding' => $linkedFinding,
            'canDismissFindings' => fn (): bool => (bool) $request->user()?->can(PermissionEnum::CanDismissFindings->value),
            // The health summary (#108), on the overview and the Licenses tab.
            'health' => fn (): ?array => ! in_array($view, [null, 'licenses'], true) || ($latest = $report()) === null ? null : $health->summary($latest->report),
            // Minute-level status per check and server (#115), on the overview, which polls it.
            'liveHealth' => fn (): array => $view === null ? app(HealthStatusService::class)->forPage($project, $now) : [],
            'range' => $range->value(),
            'kpiHistory' => fn (): array => match ($view) {
                null => [
                    'checks' => app(DashboardHistoryService::class)->checks($project, $now),
                    ...app(DashboardHistoryService::class)->requests([$project->id], $now, $range),
                    'exceptions' => app(DashboardHistoryService::class)->exceptions([$project->id], $now),
                ],
                'runtime' => app(DashboardHistoryService::class)->requests([$project->id], $now, $range),
                default => [],
            },
            // The window of the range for the picker and the chart texts (#247).
            'rangeWindow' => [
                ...$range->toArray(),
                'earliest' => $now->subDays(app(SettingsRepositoryService::class)->runtimeRetentionDays())->toIso8601ZuluString(),
                ...($dashboardPeriod === null ? [] : ['dashboardPeriod' => $dashboardPeriod]),
            ],
            'runtime' => fn (): ?array => $view === 'runtime' ? $runtime->summary($project, $range, RuntimeRoutesQueryData::fromQuery($request->query())) : null,
            'overviewRuntime' => fn (): ?array => $view === null ? $runtime->overview($project, $range) : null,
            // AI usage and estimated cost (#129), only on its tab.
            'ai' => fn (): ?array => $view === 'ai' ? app(AiUsageService::class)->summary($project, $range) : null,
            'exceptions' => fn (): array => $view === null ? $telemetry->exceptions($project) : [],
            ...($exceptionFilters !== null ? [
                'exceptionInbox' => fn (): array => $telemetry->exceptionInbox($project, $range, $exceptionFilters, $exceptionUserId, $now),
                'linkedException' => fn (): ?array => $telemetry->linkedException($project, $range, $request->string('exception')->toString()),
            ] : []),
            // Exceptions of the overview's Application section (#250).
            'exceptionsOverview' => fn (): ?array => $view === null ? $telemetry->exceptionsOverview($project, $range) : null,
            // Tells "none in this range" from "none yet" on the Exceptions tab.
            'hasExceptions' => fn (): bool => $view === 'exceptions' && $project->exceptionGroups()->exists(),
            // Schedule inventory, status and runs (#110), only on its tab.
            'schedule' => fn (): array => $schedule()['tasks'],
            'scheduleTimeline' => fn (): array => $schedule()['timeline'],
            // Chart markers of the exceptions and schedule tabs; the runtime has its own.
            'deploys' => fn (): array => in_array($view, ['exceptions', 'schedule'], true) ? $timeSeries->deploys($project, $range) : [],
            // Alert history, mutes and maintenance windows (#114), only on its tab.
            'alerts' => fn (): ?array => $view === 'alerts' ? app(ProjectAlertsService::class)->forPage($project) : null,
            'canManageAlerts' => fn (): bool => (bool) $request->user()?->can('manageAlerts', $project),
            'canManageExceptions' => fn (): bool => (bool) $request->user()?->can(PermissionEnum::CanManageExceptions->value),
            // Who an exception group or a finding may be assigned to (#254), on those two tabs.
            'assignees' => fn (): array => in_array($view, ['exceptions', 'findings'], true) ? app(ProjectAssigneeService::class)->optionsFor($project) : [],
            ...($view === 'history' ? [
                'reports' => fn (): array => $history->paginate($project, $historyPerPage),
                'historyChart' => fn (): array => $history->chart($project),
            ] : []),
            ...($view === null ? [
                'overviewDeploys' => fn (): array => $history->deploySummary($project),
            ] : []),
        ]);
    }

    /**
     * Runs the system report now instead of waiting for the daily schedule.
     */
    public function refresh(Project $project): RedirectResponse
    {
        Gate::authorize('refreshReport', $project);

        RunSystemReportJob::dispatch();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('System report started.')]);

        return to_route('projects.show', $project->slug);
    }

    /**
     * Dismisses a finding with a reason and an optional last day, or removes the dismissal (#18).
     */
    public function updateFinding(UpdateFindingDismissalRequest $request, Project $project, Finding $finding, UpdateFindingDismissalAction $updateDismissal, #[CurrentUser] User $actor): RedirectResponse
    {
        $dismissal = $request->dismissal();
        $updateDismissal->execute($finding, $actor, $dismissal);

        Inertia::flash('toast', ['type' => 'success', 'message' => $dismissal !== null ? __('Finding dismissed.') : __('Dismissal removed.')]);

        return back();
    }

    /**
     * Resolves, ignores or reopens an exception group (#26).
     */
    public function updateException(UpdateExceptionStatusRequest $request, Project $project, ExceptionGroup $exceptionGroup, UpdateExceptionStatusAction $updateStatus): RedirectResponse
    {
        $updateStatus->execute($exceptionGroup, $request->enum('status', ExceptionStatusEnum::class) ?? ExceptionStatusEnum::Open, $request->user());

        return back();
    }
}
