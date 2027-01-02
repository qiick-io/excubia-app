<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\DeliverAlertJob;
use App\Models\AlertLog;
use App\Models\AlertMute;
use App\Models\MaintenanceWindow;
use App\Models\Project;

/**
 * The project's Alerts tab (#114): the alert history (sent, failed, suppressed with its reason,
 * skipped), the mutes in force, the maintenance windows and whether alerts are paused right
 * now. Times are ISO 8601 UTC.
 */
class ProjectAlertsService
{
    /** History rows on the tab. */
    public const HISTORY_LIMIT = 100;

    /** The mutes and the maintenance windows the tab lists, each with its total. */
    public const LIST_LIMIT = 100;

    public function __construct(
        private AlertSuppressionService $suppression,
        private ReportFindingsService $findings,
    ) {}

    /**
     * @return array{history: list<array<string, mixed>>, mutes: list<array<string, mixed>>, mutesTotal: int, windows: list<array<string, mixed>>, windowsTotal: int, isInMaintenanceMode: bool}
     */
    public function forPage(Project $project): array
    {
        // ponytail: the latest HISTORY_LIMIT alerts; paginate if a project needs more.
        $history = AlertLog::query()
            ->where('project_id', $project->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(fn (AlertLog $alert): array => [
                'id' => $alert->id,
                'event' => $alert->event,
                'severity' => $alert->severity,
                'summary' => $alert->summary,
                'has_subject' => $alert->subject !== null,
                'status' => $alert->status,
                'reason' => $alert->reason,
                'deliveries' => (object) $this->deliveries($alert->deliveries),
                'created_at' => $alert->created_at->toIso8601String(),
            ])
            ->all();

        $activeMutes = AlertMute::query()->active()->where('project_id', $project->id);
        $mutes = (clone $activeMutes)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (AlertMute $mute): array => [
                'id' => $mute->id,
                'event' => $mute->event,
                'is_issue' => $mute->subject !== null,
                'label' => $mute->label,
                'until' => $mute->until?->toIso8601String(),
            ])
            ->all();

        $projectWindows = MaintenanceWindow::query()->where('project_id', $project->id);
        $windows = (clone $projectWindows)
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (MaintenanceWindow $window): array => [
                'id' => $window->id,
                'name' => $window->name,
                'recurrence' => $window->recurrence,
                'timezone' => $window->timezone,
                'starts_at' => $window->starts_at?->toIso8601String(),
                'ends_at' => $window->ends_at?->toIso8601String(),
                'weekdays' => $window->weekdays ?? [],
                'start_time' => $window->start_time,
                'duration_minutes' => $window->duration_minutes,
                'is_active' => $this->suppression->isWindowActive($window),
            ])
            ->all();

        return [
            'history' => array_values($history),
            'mutes' => array_values($mutes),
            'mutesTotal' => count($mutes) < self::LIST_LIMIT ? count($mutes) : $activeMutes->count(),
            'windows' => array_values($windows),
            'windowsTotal' => count($windows) < self::LIST_LIMIT ? count($windows) : $projectWindows->count(),
            'isInMaintenanceMode' => $this->findings->isInMaintenanceMode($project),
        ];
    }

    /**
     * The outcome per channel, the `email:<user id>` channels folded into one `email` entry and
     * the `app:<user id>` ones into one `app` entry (failed if one failed, queued while one is
     * queued), so no user id reaches the page.
     *
     * @param  array<string, string>  $deliveries
     * @return array<string, string>
     */
    private function deliveries(array $deliveries): array
    {
        $perUserChannels = [
            DeliverAlertJob::EMAIL => fn (string $channel): bool => DeliverAlertJob::emailUserId($channel) !== null,
            DeliverAlertJob::APP => fn (string $channel): bool => DeliverAlertJob::appUserId($channel) !== null,
        ];
        $folded = $deliveries;

        foreach ($perUserChannels as $foldedChannel => $isUserChannel) {
            $userDeliveries = array_filter($deliveries, $isUserChannel, ARRAY_FILTER_USE_KEY);

            if ($userDeliveries === []) {
                continue;
            }

            $folded = array_diff_key($folded, $userDeliveries);
            $folded[$foldedChannel] = match (true) {
                in_array(AlertLog::FAILED, $userDeliveries, true) => AlertLog::FAILED,
                in_array(AlertLog::QUEUED, $userDeliveries, true) => AlertLog::QUEUED,
                default => AlertLog::SENT,
            };
        }

        return $folded;
    }
}
