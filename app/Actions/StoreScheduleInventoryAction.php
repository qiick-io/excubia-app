<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Models\ScheduledTask;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\Date;

/**
 * Replaces a project's schedule inventory (#110) with the `schedule` of a report push, keyed by
 * `taskId`: a task that left the schedule is no longer expected, a task that stays keeps its
 * status and `created_at` (first seen). Called inside the report transaction.
 *
 * Entries with the same `taskId` (the same task name and expression, such as two unnamed
 * closures) become one task: their runtime runs carry that same id, so separate entries could
 * not be told apart and a suffixed copy would never match a run. The merged task is expected
 * wherever any of them is (environments joined, an empty list meaning every one; allowed in
 * maintenance if any is; the longest grace), so a failure of one entry is never hidden behind
 * another entry's narrower conditions. The first entry keeps its name and position.
 *
 * With different timezones the task is read in the one furthest ahead of UTC, where the shared
 * expression falls due first: each due-time window then also holds the runs of the entries in
 * the other timezones, so a failure of any of them lands in a window that is judged.
 * shortcut: assumes the entries' due times lie less than one period apart (true for offsets under
 * a day and the usual expressions); upgrade to one row per timezone if a schedule breaks that.
 */
class StoreScheduleInventoryAction
{
    /**
     * @param  array<mixed>  $schedule  the report's `schedule`, validated by StorePushedReportRequest
     */
    public function execute(Project $project, array $schedule): void
    {
        /** @var array<string, array<string, mixed>> $tasks */
        $tasks = [];

        foreach (array_values(array_filter($schedule, is_array(...))) as $position => $entry) {
            $taskId = (string) $entry['taskId'];
            $attributes = [
                'task' => mb_substr((string) $entry['task'], 0, 255),
                'expression' => (string) $entry['expression'],
                'timezone' => (string) $entry['timezone'],
                'is_without_overlapping' => (bool) $entry['withoutOverlapping'],
                'is_on_one_server' => (bool) $entry['onOneServer'],
                'can_run_in_maintenance_mode' => (bool) $entry['runsInMaintenanceMode'],
                'environments' => array_values(array_map(strval(...), (array) $entry['environments'])),
                'late_after_minutes' => min((int) ($entry['lateAfterMinutes'] ?? 5), 65535),
                'position' => $position,
            ];
            $first = $tasks[$taskId] ?? null;

            $tasks[$taskId] = $first === null ? $attributes : [
                ...$first,
                'can_run_in_maintenance_mode' => $first['can_run_in_maintenance_mode'] || $attributes['can_run_in_maintenance_mode'],
                'environments' => $first['environments'] === [] || $attributes['environments'] === []
                    ? []
                    : array_values(array_unique([...$first['environments'], ...$attributes['environments']])),
                'late_after_minutes' => max($first['late_after_minutes'], $attributes['late_after_minutes']),
                'timezone' => $this->utcOffset($attributes['timezone']) > $this->utcOffset($first['timezone']) ? $attributes['timezone'] : $first['timezone'],
            ];
        }

        foreach ($tasks as $taskId => $attributes) {
            ScheduledTask::query()->updateOrCreate(['project_id' => $project->id, 'task_id' => (string) $taskId], $attributes);
        }

        ScheduledTask::query()->where('project_id', $project->id)->whereNotIn('task_id', array_map(strval(...), array_keys($tasks)))->delete();
    }

    /**
     * Seconds ahead of UTC now; an unknown timezone, which the evaluation reports as unknown, never wins.
     */
    private function utcOffset(string $timezone): int
    {
        try {
            return (new DateTimeZone($timezone))->getOffset(Date::now());
        } catch (Exception) {
            return PHP_INT_MIN;
        }
    }
}
