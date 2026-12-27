<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectIngestRejection;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Reads the rejected pushes of the last 24 hours per project, for the project page and the
 * System page. The counters hold the endpoint, status and reason only (RecordIngestRejectionAction).
 */
class IngestRejectionService
{
    /**
     * One project's rejections per endpoint, status and reason, most frequent first.
     *
     * @return list<array{endpoint: string, status: int, reason: string, count: int}>
     */
    public function forProject(Project $project): array
    {
        return array_values(ProjectIngestRejection::query()->toBase()
            ->where('project_id', $project->id)
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->select(['endpoint', 'status', 'reason', DB::raw('sum(count) as total')])
            ->groupBy(['endpoint', 'status', 'reason'])
            ->orderByDesc('total')
            ->get()
            ->map(fn (object $row): array => [
                'endpoint' => (string) $row->endpoint,
                'status' => (int) $row->status,
                'reason' => (string) $row->reason,
                'count' => (int) $row->total,
            ])
            ->all());
    }

    /**
     * The projects the viewer may see that had rejections (`count`, 4xx) or accepted pushes with a
     * warning (`warnings`, such as ambiguous schedule task ids), most rejections first.
     *
     * @return list<array{name: string, slug: string, count: int, warnings: int}>
     */
    public function perProject(User $viewer): array
    {
        $totals = ProjectIngestRejection::query()->toBase()
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->whereIn('project_id', Project::query()->visibleTo($viewer)->select('id'))
            ->select(['project_id', DB::raw('sum(case when status >= 400 then count else 0 end) as rejected'), DB::raw('sum(case when status < 400 then count else 0 end) as warned')])
            ->groupBy('project_id')
            ->get()
            ->keyBy('project_id');
        $projects = Project::query()->whereIn('id', $totals->keys())->get(['id', 'name', 'slug']);

        return array_values($projects
            ->map(fn (Project $project): array => [
                'name' => $project->name,
                'slug' => $project->slug,
                'count' => (int) $totals[$project->id]->rejected,
                'warnings' => (int) $totals[$project->id]->warned,
            ])
            ->sortByDesc('count')
            ->values()
            ->all());
    }
}
