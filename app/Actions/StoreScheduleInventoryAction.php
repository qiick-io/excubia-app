<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Models\ScheduledTask;

/**
 * Replaces a project's schedule inventory (#110) with the `schedule` of a report push, keyed by
 * `taskId`: a task that left the schedule is no longer expected, a task that stays keeps its
 * status and `created_at` (first seen). Called inside the report transaction.
 *
 * Entries with the same `taskId` (the same task name and expression, such as two unnamed
 * closures) share their runtime runs, so they cannot be told apart. Identical repeats are one
 * task. Repeats that differ (timezone, environments, maintenance, grace) are ambiguous: the id is
 * left out of the inventory, so nothing judges it late or failed, and their number is kept on
 * the project (`ambiguous_schedule_task_ids`) for the warning on the project page and the System
 * page, which ask for explicit task names, as long as the applied schedule has them.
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
        $ambiguous = [];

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
            ];

            if (! isset($tasks[$taskId])) {
                $tasks[$taskId] = [...$attributes, 'position' => $position];
            } elseif ([...$attributes, 'position' => $tasks[$taskId]['position']] !== $tasks[$taskId]) {
                $ambiguous[$taskId] = true;
            }
        }

        $tasks = array_diff_key($tasks, $ambiguous);

        foreach ($tasks as $taskId => $attributes) {
            ScheduledTask::query()->updateOrCreate(['project_id' => $project->id, 'task_id' => (string) $taskId], $attributes);
        }

        ScheduledTask::query()->where('project_id', $project->id)->whereNotIn('task_id', array_map(strval(...), array_keys($tasks)))->delete();

        // The schedule that applies now decides the warning: a clean one clears it.
        Project::query()->whereKey($project->id)->update(['ambiguous_schedule_task_ids' => min(count($ambiguous), 65535)]);
        $project->ambiguous_schedule_task_ids = min(count($ambiguous), 65535);
    }
}
