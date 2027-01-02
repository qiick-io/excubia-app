<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\ProjectAlertsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The next cursor page of the Alerts tab's mutes or maintenance windows, as JSON (#952). */
class ProjectAlertListController extends Controller
{
    public function __invoke(Request $request, Project $project, string $list, ProjectAlertsService $alerts): JsonResponse
    {
        Gate::authorize('view', $project);

        return response()->json($alerts->listPage($project, $list, $request->query('cursor')));
    }
}
