<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Data\PortfolioPageData;
use App\Models\AlertMute;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Services\AlertSuppressionService;
use App\Services\AssistantQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * What silences the alerts of a project, whoever set it up, so UnmuteAlertTool can end it: the
 * mutes in force (`target: rule`), or the maintenance windows that are open or still to come
 * (`target: maintenance_window`). It needs `can-manage-alerts`, like ending them.
 *
 * A mute's label and subject stay out: the label can name an assignee and the subject can be a file path.
 */
class ListAlertMutesTool extends AssistantTool
{
    /** Most rows one call returns, so a tool result stays small. */
    public const int LIMIT = 100;

    public function description(): Stringable|string
    {
        return 'List what silences the alerts of one project now, whoever set it up: the mutes in force (target "rule") with their alert event, whether they cover the whole event or one issue of it, start and end (null is forever), and whether the user set them; or the maintenance windows that are open or still to come (target "maintenance_window"). Returns the ids that UnmuteAlert takes. At most '.self::LIMIT.' rows a call, newest first; pass nextCursor back as cursor for the next page until it is null.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug, from ListProjects.')->required(),
            'target' => $schema->string()->enum(['rule', 'maintenance_window'])->description('List the alert mutes, or the maintenance windows.')->required(),
            'cursor' => $schema->string()->description('nextCursor of the previous call, for the next page.'),
        ];
    }

    protected function rules(Request $request): array
    {
        return [
            'project' => ['required', 'string'],
            'target' => ['required', Rule::in(['rule', 'maintenance_window'])],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:1024'],
        ];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        $project = Project::query()->visibleTo($this->user)->where('slug', (string) $request['project'])->first();

        if ($project === null) {
            return null;
        }

        if (! $this->user->can('manageAlerts', $project)) {
            return ['error' => 'The user lacks the permission for this action on this project.'];
        }

        $cursor = PortfolioPageData::keysetCursor($request['cursor'] ?? null);

        return ['project' => $project->slug, ...($request['target'] === 'rule' ? $this->mutes($project, $cursor) : $this->windows($project, $cursor))];
    }

    /**
     * @return array{mutes: list<array<string, mixed>>, nextCursor: string|null, isTruncated: bool}
     */
    private function mutes(Project $project, Cursor|string $cursor): array
    {
        $page = AlertMute::query()->active()->where('project_id', $project->id)->orderByDesc('public_id')
            ->cursorPaginate(self::LIMIT, ['*'], 'cursor', $cursor);
        $next = $page->nextCursor()?->encode();

        return [
            'mutes' => array_values($page->getCollection()->map(fn (AlertMute $mute): array => [
                'id' => $mute->public_id,
                'event' => $mute->event,
                'isIssue' => $mute->subject !== null,
                'isMine' => $mute->user_id === $this->user->id,
                'since' => $mute->created_at?->toIso8601String(),
                'until' => $mute->until?->toIso8601String(),
            ])->all()),
            'nextCursor' => $next,
            'isTruncated' => $next !== null,
        ];
    }

    /**
     * @return array{maintenanceWindows: list<array<string, mixed>>, nextCursor: string|null, isTruncated: bool}
     */
    private function windows(Project $project, Cursor|string $cursor): array
    {
        $suppression = app(AlertSuppressionService::class);
        $page = MaintenanceWindow::query()
            ->where('project_id', $project->id)
            ->where(fn ($current) => $current->where('recurrence', MaintenanceWindow::WEEKLY)->orWhere('ends_at', '>', Date::now()))
            ->orderByDesc('public_id')
            ->cursorPaginate(self::LIMIT, ['*'], 'cursor', $cursor);
        $next = $page->nextCursor()?->encode();

        return [
            'maintenanceWindows' => array_values($page->getCollection()->map(fn (MaintenanceWindow $window): array => [
                'id' => $window->public_id,
                'name' => $window->name,
                'isActive' => $suppression->isWindowActive($window),
                'recurrence' => $window->recurrence,
                'timezone' => $window->timezone,
                'startsAt' => $window->starts_at?->toIso8601String(),
                'endsAt' => $window->ends_at?->toIso8601String(),
                'weekdays' => $window->weekdays,
                'startTime' => $window->start_time,
                'durationMinutes' => $window->duration_minutes,
            ])->all()),
            'nextCursor' => $next,
            'isTruncated' => $next !== null,
        ];
    }
}
