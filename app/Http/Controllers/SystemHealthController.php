<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SystemHealthService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * `/settings/system` (#117): the health of this Excubia install, behind `can-show-system`, with
 * per-project rows limited to the projects the viewer may see (#152).
 */
class SystemHealthController extends Controller
{
    public function index(SystemHealthService $systemHealth, #[CurrentUser] User $viewer): Response
    {
        Gate::authorize('viewAny', SystemHealthService::class);

        return Inertia::render('settings/system', $systemHealth->snapshot($viewer));
    }

    /** The next cursor page of one of the page's project lists, as JSON. */
    public function listPage(Request $request, string $list, SystemHealthService $systemHealth, #[CurrentUser] User $viewer): JsonResponse
    {
        Gate::authorize('viewAny', SystemHealthService::class);

        return response()->json($systemHealth->listPage($viewer, $list, $request->query('cursor')));
    }
}
