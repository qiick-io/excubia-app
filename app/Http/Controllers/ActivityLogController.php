<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ActivityEventEnum;
use App\Http\Requests\ActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Activity log browser with user, action, log and date filters, behind `can-show-activity-logs`
 * (ActivityPolicy). Copied from qiick-io/externa-core.
 */
class ActivityLogController extends Controller
{
    public function index(ActivityLogRequest $request, ActivityLogService $activityLogs, #[CurrentUser] User $viewer): Response
    {
        Gate::authorize('viewAny', Activity::class);

        $filters = $request->activityFilters();

        return Inertia::render('admin/activity-logs/index', [
            'activityLogs' => ActivityLogResource::collection($activityLogs->filteredQuery($filters, $viewer)
                ->paginate($request->perPage())
                ->withQueryString()),
            // Labels for the selected users of the user filter; the picker searches the rest.
            'users' => User::query()->visibleTo($viewer)
                ->whereIn('id', $filters['user_ids'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name', 'email'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]),
            'events' => ActivityEventEnum::values(),
            'logNames' => ActivityLogRequest::LOG_NAMES,
            'filters' => $filters,
        ]);
    }
}
