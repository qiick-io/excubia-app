<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\FleetCalendarQueryData;
use App\Data\PortfolioPageData;
use App\Http\Requests\ListQueryRequest;
use App\Models\HealthReport;
use App\Models\Project;
use App\Services\FleetCalendarService;
use App\Services\FleetService;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fleet pages (`/fleet/{view}`): upgrade readiness (#19), advisory exposure (#20) and the
 * end-of-life calendar (#23) across the projects the user may see, behind `can-show-projects`.
 * Only the open view is computed.
 */
class FleetController extends Controller
{
    private const int PROJECT_PAGE_SIZE = 50;

    /**
     * The Fleet tabs; the first is `/fleet`.
     *
     * @var list<string>
     */
    public const VIEWS = ['readiness', 'advisories', 'eol'];

    public function show(ListQueryRequest $request, FleetService $fleet, FleetCalendarService $calendar, string $view = 'readiness'): Response
    {
        Gate::authorize('viewAny', Project::class);

        $projects = Project::query()->visibleTo($request->user());
        $search = trim($request->string('search')->limit(255, '')->toString());

        if ($view === 'advisories') {
            $fleet->narrowToAdvisoryMatches($projects, $search);
        }

        $page = (clone $projects)->orderBy('name')->orderBy('public_id')
            ->cursorPaginate(self::PROJECT_PAGE_SIZE, ['projects.*'], 'projects_cursor', PortfolioPageData::cursor($request->query('projects_cursor')))
            ->withQueryString();
        $visibleProjects = $page->getCollection();
        $projectPage = fn (): array => PortfolioPageData::links($page, $projects->count());

        if ($view === 'eol') {
            return Inertia::render('fleet/index', [
                'view' => $view,
                'projectPage' => $projectPage,
                'calendar' => fn () => $calendar->list(
                    $visibleProjects->load(['latestReport' => fn ($reports) => $reports->select(HealthReport::SUMMARY_COLUMNS)->withReportFields(['project']),
                        'projectGroups' => fn ($groups) => $groups->orderBy('name')->limit(self::PROJECT_PAGE_SIZE),
                    ]),
                    FleetCalendarQueryData::fromQuery($request->query(), $request->perPage()),
                ),
            ]);
        }

        return Inertia::render('fleet/index', [
            'view' => $view,
            'projectPage' => $projectPage,
            'readiness' => fn (): ?array => $view === 'readiness' ? $fleet->upgradeReadiness($visibleProjects->load('latestReport')) : null,
            'advisories' => $view === 'advisories' ? $fleet->advisoryExposure($visibleProjects, $search) : null,
            'dismissedAdvisories' => $view === 'advisories' ? $fleet->dismissedAdvisories($visibleProjects, $search) : null,
            // Pre-fills the search, so a link can open the page on one package or advisory.
            'search' => $search,
            'advisoryCoverage' => $view === 'advisories' ? $fleet->advisoryCoverage($visibleProjects, $search) : null,
            'calendar' => null,
        ]);
    }
}
