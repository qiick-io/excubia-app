<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectIngestRejection;
use Illuminate\Database\Query\Builder as QueryBuilder;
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

    /** The projects with rejected pushes in the last 24 hours, as a subquery. */
    public function rejectedProjectIds(): QueryBuilder
    {
        return ProjectIngestRejection::query()->toBase()
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->select('project_id');
    }

    /**
     * The rejected pushes of the last 24 hours of the given projects (one page of a list).
     *
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    public function totalsFor(array $projectIds): array
    {
        return array_map(intval(...), ProjectIngestRejection::query()->toBase()
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->whereIntegerInRaw('project_id', $projectIds)
            ->select(['project_id', DB::raw('sum(count) as total')])
            ->groupBy('project_id')
            ->pluck('total', 'project_id')
            ->all());
    }
}
