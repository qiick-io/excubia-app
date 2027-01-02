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
     * The projects the viewer may see that had rejections, most rejections first: the first
     * `$limit` and how many there are.
     *
     * @return array{projects: list<array{name: string, slug: string, count: int}>, total: int}
     */
    public function perProject(User $viewer, int $limit): array
    {
        $totals = ProjectIngestRejection::query()->toBase()
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->whereIn('project_id', Project::query()->visibleTo($viewer)->select('id'))
            ->select(['project_id', DB::raw('sum(count) as total')])
            ->groupBy('project_id');
        $top = (clone $totals)->orderByDesc('total')->orderBy('project_id')->limit($limit)->pluck('total', 'project_id');
        $projects = Project::query()->whereIn('id', $top->keys())->get(['id', 'name', 'slug']);

        return [
            'projects' => array_values($projects
                ->map(fn (Project $project): array => ['name' => $project->name, 'slug' => $project->slug, 'count' => (int) $top[$project->id]])
                ->sortByDesc('count')
                ->values()
                ->all()),
            'total' => $top->count() < $limit ? $top->count() : DB::query()->fromSub($totals, 'project_totals')->count(),
        ];
    }
}
