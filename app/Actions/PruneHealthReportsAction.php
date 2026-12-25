<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Services\ProjectPerimeterService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the newest `$keep` reports of every project (by `received_at`) and deletes the rest.
 */
class PruneHealthReportsAction
{
    public function __construct(private readonly PruneRowsAction $pruneRows) {}

    /**
     * @return int number of deleted reports, or of the reports a dry run would delete
     */
    public function execute(int $keep, bool $isDryRun = false): int
    {
        $deleted = 0;

        app(ProjectPerimeterService::class)->scheduledProjects()->select('id')->each(function (Project $project) use ($keep, $isDryRun, &$deleted): void {
            $oldReports = $project->healthReports()->getQuery();

            if ($keep > 0) {
                $oldestKept = $project->healthReports()
                    ->orderByDesc('received_at')
                    ->orderByDesc('id')
                    ->offset($keep - 1)
                    ->first(['received_at', 'id']);

                if ($oldestKept === null) {
                    return;
                }

                // A report arriving after the comparison ran must remain in the history.
                $oldReports->where(fn (Builder $reports) => $reports
                    ->where('received_at', '<', $oldestKept->received_at)
                    ->orWhere(fn (Builder $tied) => $tied
                        ->where('received_at', $oldestKept->received_at)
                        ->where('id', '<', $oldestKept->id)));
            }

            $deleted += $this->pruneRows->execute($oldReports->toBase(), $isDryRun);
        });

        return $deleted;
    }
}
