<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\TimeRangeData;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Services\DashboardHistoryService;
use App\Services\DashboardOverviewService;
use App\Services\EffectivePermissionResolverService;
use App\Services\FindingsTrendService;
use App\Services\HealthStatusService;
use App\Services\InstanceHealthService;
use App\Services\ProjectAssigneeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home page (#77): the issue-first overview of the projects the user may see, scoped to one
 * project and a period from the URL (`?project=slug&period=14`). An unknown project or period
 * falls back to all projects and 14 days. `?group=id` narrows the page, the project picker
 * included, to the projects of one project group (#252); only groups holding a project the user
 * can see are offered, and an unknown group shows every project. Users without
 * `can-show-projects` see the page without projects. The project list shows each project's live health (#143), which the page polls on
 * its own: every prop is a closure, so that partial reload computes `liveHealth` only.
 */
class DashboardController extends Controller
{
    public const DEFAULT_PERIOD = 14;

    public function index(Request $request, DashboardOverviewService $overview, FindingsTrendService $trend, HealthStatusService $health, InstanceHealthService $instanceHealth): Response
    {
        $canViewProjects = (bool) $request->user()?->can('viewAny', Project::class);
        $period = in_array($request->integer('period'), TimeRangeData::DASHBOARD_PERIODS, true) ? $request->integer('period') : self::DEFAULT_PERIOD;
        $instanceHealthProps = $this->instanceHealthProps($request, $instanceHealth);

        if (! $canViewProjects) {
            return Inertia::render('dashboard', [
                'canViewProjects' => false,
                'projects' => [],
                'projectGroups' => [],
                'scope' => ['project' => null, 'group' => null, 'period' => $period, 'isAssignedToMe' => false],
                'overview' => null,
                'trend' => [],
                'kpiHistory' => [],
                'liveHealth' => (object) [],
                'assignedToMe' => [],
                ...$instanceHealthProps,
            ]);
        }

        $projectGroups = ProjectGroup::query()
            ->whereHas('projects', fn ($groupProjects) => $groupProjects->visibleTo($request->user()))
            ->orderBy('name')
            ->get(['id', 'public_id', 'name']);
        $group = $projectGroups->firstWhere('id', $request->integer('group'));
        $projects = Project::query()
            ->visibleTo($request->user())
            ->when($group !== null, fn ($query) => $query->whereHas('projectGroups', fn ($groups) => $groups->whereKey($group?->id)))
            ->orderBy('name')
            ->get();
        $selected = $projects->firstWhere('slug', $request->string('project')->toString());
        // `?assigned=me` narrows the top issues to the user's findings (#332), as on the lists.
        $isAssignedToMe = $request->query('assigned') === 'me';
        $scoped = fn (): Collection => ($selected === null ? $projects : $projects->where('id', $selected->id)->values())->loadMissing('latestReport');

        return Inertia::render('dashboard', [
            'canViewProjects' => true,
            'projects' => fn (): array => ProjectResource::collection($projects->loadMissing('latestReport'))->resolve(),
            'projectGroups' => fn (): array => $projectGroups->map(fn (ProjectGroup $projectGroup): array => ['id' => $projectGroup->id, 'publicId' => $projectGroup->public_id, 'name' => $projectGroup->name])->all(),
            'scope' => ['project' => $selected?->slug, 'group' => $group?->id, 'period' => $period, 'isAssignedToMe' => $isAssignedToMe],
            'overview' => fn (): array => $overview->overview($scoped(), $period, $isAssignedToMe ? $request->user() : null),
            'trend' => fn (): array => $trend->daily($scoped(), $period),
            'kpiHistory' => function () use ($scoped, $period): array {
                $now = CarbonImmutable::instance(Date::now());
                $projects = $scoped();
                $projectIds = array_values($projects->pluck('id')->all());
                $history = app(DashboardHistoryService::class);

                return [
                    ...$history->requests($projectIds, $now),
                    'exceptions' => $history->exceptions($projectIds, $now, $period),
                ];
            },
            'liveHealth' => fn (): object => (object) $health->summaries($projects),
            // Open exception groups and findings assigned to the user, per project (#254).
            'assignedToMe' => fn (): array => app(ProjectAssigneeService::class)->assignedTo($request->user(), $projects),
            ...$instanceHealthProps,
        ]);
    }

    /**
     * The instance health snapshot is withheld unless the viewer is an admin or super-admin,
     * including a grant that comes from a group. A delegated System operator is not enough.
     *
     * @return array{instanceHealth?: \Closure(): (array<string, mixed>|null)}
     */
    private function instanceHealthProps(Request $request, InstanceHealthService $instanceHealth): array
    {
        $viewer = $request->user();

        if (! $viewer instanceof User || ! app(EffectivePermissionResolverService::class)->isAdmin($viewer)) {
            return [];
        }

        return ['instanceHealth' => fn (): ?array => $instanceHealth->snapshot()];
    }
}
