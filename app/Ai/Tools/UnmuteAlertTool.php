<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Actions\DeleteMaintenanceWindowAction;
use App\Actions\UnmuteAlertAction;
use App\Enums\AlertEventEnum;
use App\Models\AlertMute;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Undoes MuteAlertTool (#320) with the actions of the Alerts tab (#114), behind
 * `can-manage-alerts`: ends one mute by its id or every mute of one alert event of the
 * project (`target: rule`), or closes a maintenance window by its id (`target: maintenance_window`).
 * Who opened it does not matter: ListAlertMutesTool gives the ids.
 */
class UnmuteAlertTool extends AssistantWriteTool
{
    /** The mutes one ID page of an event-wide unmute holds. */
    private const MUTE_PAGE_SIZE = 100;

    public function description(): Stringable|string
    {
        return 'End what silences the alerts of one project, whoever set it up: one mute by its id or every mute of an alert event (target "rule"), or a maintenance window by its id (target "maintenance_window"). The ids come from ListAlertMutes. Needs the user\'s approval.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug, from ListProjects.')->required(),
            'target' => $schema->string()->enum(['rule', 'maintenance_window'])->description('Unmute an alert event, or close a maintenance window.')->required(),
            'event' => $schema->string()->enum(AlertEventEnum::selectableValues())->description('For a rule: the alert event to unmute, with all its mutes. Leave it out with mute_id.'),
            'mute_id' => $schema->string()->description('For a rule: the UUID of the one mute to end, from ListAlertMutes.'),
            'maintenance_window_id' => $schema->string()->description('For a window: its UUID, from ListAlertMutes or MuteAlert.'),
        ];
    }

    protected function ability(Request $request): string
    {
        return 'manageAlerts';
    }

    protected function rules(Request $request): array
    {
        return [
            'target' => ['required', Rule::in(['rule', 'maintenance_window'])],
            'event' => [Rule::requiredIf(($request['target'] ?? null) === 'rule' && blank($request['mute_id'] ?? null)), 'nullable', Rule::in(AlertEventEnum::selectableValues())],
            // One or the other: with both, ending "this mute" would silently end every mute of the event.
            'mute_id' => ['nullable', 'prohibits:event', 'uuid'],
            'maintenance_window_id' => ['required_if:target,maintenance_window', 'nullable', 'uuid'],
        ];
    }

    protected function write(Project $project, Request $request): array
    {
        if ($request['target'] === 'maintenance_window') {
            $window = MaintenanceWindow::query()->where('project_id', $project->id)->where('public_id', strtolower((string) $request['maintenance_window_id']))->first();

            if ($window === null) {
                return ['error' => 'This project has no maintenance window with this id.'];
            }

            app(DeleteMaintenanceWindowAction::class)->execute($window, $this->user);

            return ['project' => $project->slug, 'closedMaintenanceWindowId' => $window->public_id];
        }

        if (filled($request['mute_id'] ?? null)) {
            $mute = AlertMute::query()->where('project_id', $project->id)->where('public_id', strtolower((string) $request['mute_id']))->first();

            if ($mute === null) {
                return ['error' => 'This project has no mute with this id.'];
            }

            app(UnmuteAlertAction::class)->execute($mute, $this->user);

            return ['project' => $project->slug, 'event' => $mute->event, 'endedMutes' => 1];
        }

        $endedMutes = 0;

        // ID pages keep a long-lived project's mutes of one rule out of memory.
        AlertMute::query()->where('project_id', $project->id)->where('event', (string) $request['event'])
            ->chunkById(self::MUTE_PAGE_SIZE, function (Collection $mutes) use (&$endedMutes): void {
                foreach ($mutes as $mute) {
                    app(UnmuteAlertAction::class)->execute($mute, $this->user);
                    $endedMutes++;
                }
            });

        return ['project' => $project->slug, 'event' => (string) $request['event'], 'endedMutes' => $endedMutes];
    }
}
