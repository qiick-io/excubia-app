<?php

declare(strict_types=1);

namespace App\Actions;

use Illuminate\Database\Query\Builder;

/** Deletes old rows in bounded batches so retention releases locks between statements. */
class PruneRowsAction
{
    public const BATCH_SIZE = 5000;

    /** Let the database use the retention index directly and evaluate the predicate at deletion. */
    public function execute(Builder $query, bool $isDryRun = false): int
    {
        if ($isDryRun) {
            return $query->count();
        }

        $deleted = 0;

        do {
            $batch = (clone $query)->limit(self::BATCH_SIZE)->delete();
            $deleted += $batch;
        } while ($batch === self::BATCH_SIZE);

        return $deleted;
    }
}
