<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ScheduleContextData;
use App\Data\ScheduledTaskEvaluationData;
use App\Enums\AlertEventEnum;
use App\Enums\ScheduledTaskStatusEnum;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskRun;
use App\Services\AlertDispatcherService;
use App\Services\ReportFindingsService;
use App\Services\ScheduledTaskEvaluationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates the schedule of one project (#110) and stores each task's status, due times and last
 * run. Runs after a runtime batch with scheduled tasks and every background interval; the project
 * row is locked first, so two runs at once cannot both send an alert. When `excubia:heartbeat` is late or missed too, the other tasks that are
 * late or missed are `scheduler_down`: one `schedule.scheduler_down` alert instead of one per
 * task. Alerts (#22): `schedule.missed` and `schedule.failed` once per problem until the task is
 * fine again; never for a low-confidence status (sampled runs, unknown environment).
 *
 * Bounded: a project holds at most StorePushedReportRequest::MAX_SCHEDULE_ENTRIES (500) tasks,
 * because each report push replaces the inventory. Per task, SQL folds the runs to the earliest
 * run per due window and outcome, so at most MAX_DUE_TIMES windows times the outcomes leave SQL.
 */
class EvaluateScheduledTasksAction
{
    public function __construct(
        private ScheduledTaskEvaluationService $evaluation,
        private ReportFindingsService $findings,
        private AlertDispatcherService $alerts,
    ) {}

    public function execute(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            Project::query()->whereKey($project->id)->lockForUpdate()->first();
            $this->evaluate($project);
        });
    }

    private function evaluate(Project $project): void
    {
        $tasks = ScheduledTask::query()->where('project_id', $project->id)->orderBy('position')->get();

        if ($tasks->isEmpty()) {
            return;
        }

        $context = $this->context($project);

        /** @var array<int, ScheduledTaskEvaluationData> $results */
        $results = [];

        foreach ($tasks as $task) {
            $results[$task->id] = $this->evaluation->evaluate($task, $context, $this->windowRuns($project, $task, $context));
        }

        $heartbeat = $tasks->firstWhere('task', ScheduledTask::HEARTBEAT_TASK);
        $isSchedulerDown = $heartbeat !== null && $results[$heartbeat->id]->status->isMissingRun();

        foreach ($tasks as $task) {
            $result = $results[$task->id];

            if ($isSchedulerDown && $task->isNot($heartbeat) && $result->status->isMissingRun()) {
                $result = new ScheduledTaskEvaluationData(ScheduledTaskStatusEnum::SchedulerDown, $result->dueAt, $result->nextDueAt, $result->isLowConfidence);
            }

            $this->store($project, $task, $result, $task->is($heartbeat));
        }
    }

    /**
     * The earliest run per due window and outcome: all that judging a due time needs (a failure,
     * the earliest finish, any run), however many minutes a noisy sender reports.
     *
     * @return iterable<ScheduledTaskRun>
     */
    private function windowRuns(Project $project, ScheduledTask $task, ScheduleContextData $context): iterable
    {
        $dueTimes = $this->evaluation->dueTimes($task, $context);

        if ($dueTimes === []) {
            return [];
        }

        // Due times are newest first, so the first one a bucket reaches is its window.
        $window = 'case '.implode(' ', array_fill(0, count($dueTimes), 'when bucket >= ? then ?')).' end';
        $bindings = array_merge(...array_map(fn (CarbonImmutable $dueAt, int $index): array => [$dueAt, $index], $dueTimes, array_keys($dueTimes)));

        return ScheduledTaskRun::query()
            ->where('project_id', $project->id)
            ->where('task_id', $task->task_id)
            ->where('bucket', '>=', end($dueTimes))
            ->selectRaw('outcome, min(bucket) as bucket')
            ->groupByRaw($window.', outcome', $bindings)
            ->get();
    }

    private function context(Project $project): ScheduleContextData
    {
        $runs = ScheduledTaskRun::query()->where('project_id', $project->id);
        $oldest = (clone $runs)->min('bucket');
        $isInMaintenanceMode = $this->findings->isInMaintenanceMode($project);

        return new ScheduleContextData(
            now: CarbonImmutable::instance(Date::now()),
            // The reported environment (core #203); older cores and the standalone CLI send none,
            // so the environment of the latest exception group stands in, else it stays unknown.
            environment: $project->environment ?? $project->exceptionGroups()->orderByDesc('last_seen_at')->value('environment'),
            isInMaintenanceMode: $isInMaintenanceMode,
            sampleRate: ($rate = (clone $runs)->orderByDesc('bucket')->value('sample_rate')) === null ? null : (float) $rate,
            runsSince: $oldest === null ? null : CarbonImmutable::parse((string) $oldest, 'UTC'),
        );
    }

    /**
     * Stores the result, then alerts when the task enters `missed` or `failed` (the heartbeat:
     * `schedule.scheduler_down`) with confidence and that problem was not alerted yet.
     */
    private function store(Project $project, ScheduledTask $task, ScheduledTaskEvaluationData $result, bool $isHeartbeat): void
    {
        $lastRun = ScheduledTaskRun::query()
            ->where('project_id', $project->id)
            ->where('task_id', $task->task_id)
            ->orderByDesc('bucket')
            ->orderByRaw("case outcome when 'failed' then 0 when 'finished' then 1 else 2 end")
            ->first();
        $now = Date::now();

        $event = match (true) {
            $result->isLowConfidence => null,
            $isHeartbeat && $result->status === ScheduledTaskStatusEnum::Missed => AlertEventEnum::SchedulerDown,
            $result->status === ScheduledTaskStatusEnum::Missed => AlertEventEnum::ScheduleMissed,
            $result->status === ScheduledTaskStatusEnum::Failed => AlertEventEnum::ScheduleFailed,
            default => null,
        };

        if ($event !== null && $task->alerted_status !== $result->status) {
            $this->alerts->dispatch($event, $project, "{$task->task} ({$task->expression}): {$result->status->value}", [
                'taskId' => $task->task_id,
                'task' => $task->task,
                'expression' => $task->expression,
                'timezone' => $task->timezone,
                'dueAt' => $result->dueAt?->toIso8601ZuluString(),
            ], subject: $task->task_id);
            $task->alerted_status = $result->status;
        } elseif ($result->status->isHealthy()) {
            $task->alerted_status = null;
        }

        $task->forceFill([
            'status_changed_at' => $task->status === $result->status ? $task->status_changed_at : $now,
            'status' => $result->status,
            'is_low_confidence' => $result->isLowConfidence,
            'last_due_at' => $result->dueAt,
            'next_due_at' => $result->nextDueAt,
            'last_run_at' => $lastRun?->bucket,
            'last_outcome' => $lastRun?->outcome,
            'evaluated_at' => $now,
        ])->save();
    }
}
