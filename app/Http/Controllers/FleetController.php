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
            $advisories = $fleet->advisories($projects, $search);

            return Inertia::render('fleet/index', [
                'view' => $view,
                'advisories' => $advisories['advisories'],
                'dismissedAdvisories' => $advisories['dismissed'],
                'advisoryCoverage' => $advisories['coverage'],
                'search' => $search,
                'readiness' => null,
                'calendar' => null,
            ]);
        }

        if ($view === 'readiness') {
            $ranked = $fleet->rankedProjects($projects);
            $tables = $request->applySearch(clone $ranked, ['name', 'slug']);
            $status = match ($request->query('status')) {
                'blocked' => 0,
                'ready' => 1,
                'unknown' => 2,
                default => null,
            };
            $page = $tables->when($status !== null, fn ($rows) => $rows->where('readiness_rank', $status))
                ->when($request->query('plan') === '1', fn ($rows) => $rows->where('plan_steps', '>', 0))
                ->orderBy('readiness_rank')->orderByDesc('blocker_count')->orderBy('name')->orderBy('public_id')
                ->paginate(self::PROJECT_PAGE_SIZE)->withQueryString();

            return Inertia::render('fleet/index', [
                'view' => $view,
                'projectPage' => fn (): array => PortfolioPageData::links($page, $page->total()),
                'readiness' => fn (): array => [...$fleet->readinessTotals($ranked), 'projects' => $fleet->upgradeReadiness($page->getCollection()->load('latestReport'))],
                'advisories' => null,
                'calendar' => null,
                'search' => $search,
            ]);
        }

        // The calendar pages projects by public key to keep group and report hydration bounded.
        $page = (clone $projects)->orderBy('name')->orderBy('public_id')
            ->cursorPaginate(self::PROJECT_PAGE_SIZE, ['projects.*'], 'projects_cursor', PortfolioPageData::cursor($request->query('projects_cursor')))
            ->withQueryString();

        return Inertia::render('fleet/index', [
            'view' => $view,
            'projectPage' => fn (): array => PortfolioPageData::links($page, $projects->count()),
            'calendar' => fn () => $calendar->list(
                $page->getCollection()->load(['latestReport' => fn ($reports) => $reports->select(HealthReport::SUMMARY_COLUMNS)->withReportFields(['project']),
                    'projectGroups' => fn ($groups) => $groups->orderBy('name')->limit(self::PROJECT_PAGE_SIZE),
                ]),
                FleetCalendarQueryData::fromQuery($request->query(), $request->perPage()),
            ),
        ]);
    }
}
