<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\PortfolioPageData;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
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

    public const int PORTFOLIO_PAGE_SIZE = 25;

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

        $visibleProjects = Project::query()->visibleTo($request->user());
        $visibleGroups = ProjectGroup::query()->whereHas('projects', fn ($projects) => $projects->visibleTo($request->user()));
        $groupReference = $request->query('group');
        abort_if(is_string($groupReference) && ctype_digit($groupReference), 404);
        $group = is_string($groupReference) && Str::isUuid($groupReference)
            ? (clone $visibleGroups)->firstWhere('public_id', $groupReference)
            : null;
        $projectQuery = (clone $visibleProjects)
            ->when($group !== null, fn ($query) => $query->whereHas('projectGroups', fn ($groups) => $groups->whereKey($group?->id)));
        $selectedSlug = $request->string('project')->toString();
        $selected = $selectedSlug === '' ? null : (clone $projectQuery)->firstWhere('slug', $selectedSlug);
        $isAssignedToMe = $request->query('assigned') === 'me';
        $scope = (clone $projectQuery)->when($selected !== null, fn ($projects) => $projects->whereKey($selected?->id));
        $projectPage = (clone $projectQuery)->orderBy('name')->orderBy('public_id')->cursorPaginate(
            self::PORTFOLIO_PAGE_SIZE, ['projects.*'], 'projects_cursor', PortfolioPageData::cursor($request->query('projects_cursor')),
        )->withQueryString();
        $projects = $projectPage->getCollection();

        if ($selected !== null && ! $projects->contains($selected)) {
            $projects = $projects->concat([$selected]);
        }

        $groupPage = (clone $visibleGroups)->orderBy('name')->orderBy('public_id')->cursorPaginate(
            self::PORTFOLIO_PAGE_SIZE, ['id', 'public_id', 'name'], 'groups_cursor', PortfolioPageData::cursor($request->query('groups_cursor')),
        )->withQueryString();
        $projectGroups = $groupPage->getCollection();

        if ($group !== null && ! $projectGroups->contains($group)) {
            $projectGroups = $projectGroups->concat([$group]);
        }

        $scoped = fn () => ($selected === null ? $projects : $projects->where('id', $selected->id)->values())->loadMissing('latestReport');
        $projectIds = (clone $scope)->select('projects.id')->toBase();

        return Inertia::render('dashboard', [
            'canViewProjects' => true,
            'projects' => fn (): array => ProjectResource::collection($projects->loadMissing('latestReport'))->resolve(),
            'projectGroups' => fn (): array => $projectGroups->map(fn (ProjectGroup $projectGroup): array => ['id' => $projectGroup->public_id, 'name' => $projectGroup->name])->all(),
            'projectsPage' => fn (): array => PortfolioPageData::links($projectPage, $projectQuery->count()),
            'groupsPage' => fn (): array => PortfolioPageData::links($groupPage, $visibleGroups->count()),
            'scope' => ['project' => $selected?->slug, 'group' => $group?->public_id, 'period' => $period, 'isAssignedToMe' => $isAssignedToMe],
            'overview' => fn (): array => $overview->overview($scoped(), $period, $isAssignedToMe ? $request->user() : null, $scope),
            'trend' => fn (): array => $trend->dailyFor(clone $scope, $period),
            'kpiHistory' => function () use ($projectIds, $period): array {
                $now = CarbonImmutable::instance(Date::now());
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
