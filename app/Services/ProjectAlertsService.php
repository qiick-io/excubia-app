<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\PortfolioPageData;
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

    /** The mutes or maintenance windows one cursor page of the tab holds. */
    public const LIST_PAGE_SIZE = 100;

    /** The lists the tab loads page by page. */
    public const LISTS = ['mutes', 'windows'];

    public function __construct(
        private AlertSuppressionService $suppression,
        private ReportFindingsService $findings,
    ) {}

    /**
     * @return array{history: list<array<string, mixed>>, mutes: list<array<string, mixed>>, mutesNext: string|null, mutesTotal: int, windows: list<array<string, mixed>>, windowsNext: string|null, windowsTotal: int, isInMaintenanceMode: bool}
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

        $mutes = $this->listPage($project, 'mutes');
        $windows = $this->listPage($project, 'windows');

        return [
            'history' => array_values($history),
            'mutes' => $mutes['data'],
            'mutesNext' => $mutes['next'],
            'mutesTotal' => $mutes['total'],
            'windows' => $windows['data'],
            'windowsNext' => $windows['next'],
            'windowsTotal' => $windows['total'],
            'isInMaintenanceMode' => $this->findings->isInMaintenanceMode($project),
        ];
    }

    /**
     * One cursor page of the mutes in force (newest first) or of the maintenance windows (by
     * name), with the cursor of the next page and the list's total. The cursor holds names and
     * public UUIDs only.
     *
     * @return array{data: list<array<string, mixed>>, next: string|null, total: int}
     */
    public function listPage(Project $project, string $list, mixed $cursor = null): array
    {
        if ($list === 'mutes') {
            $mutes = AlertMute::query()->active()->where('project_id', $project->id);
            $page = (clone $mutes)->orderByDesc('public_id')
                ->cursorPaginate(self::LIST_PAGE_SIZE, ['*'], 'cursor', PortfolioPageData::keysetCursor($cursor));

            return [
                'data' => array_values($page->getCollection()->map(fn (AlertMute $mute): array => [
                    'id' => $mute->id,
                    'event' => $mute->event,
                    'is_issue' => $mute->subject !== null,
                    'label' => $mute->label,
                    'until' => $mute->until?->toIso8601String(),
                ])->all()),
                'next' => $page->nextCursor()?->encode(),
                'total' => $mutes->count(),
            ];
        }

        $windows = MaintenanceWindow::query()->where('project_id', $project->id);
        $page = (clone $windows)->orderBy('name')->orderBy('public_id')
            ->cursorPaginate(self::LIST_PAGE_SIZE, ['*'], 'cursor', PortfolioPageData::keysetCursor($cursor, ['name']));

        return [
            'data' => array_values($page->getCollection()->map(fn (MaintenanceWindow $window): array => [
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
            ])->all()),
            'next' => $page->nextCursor()?->encode(),
            'total' => $windows->count(),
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
