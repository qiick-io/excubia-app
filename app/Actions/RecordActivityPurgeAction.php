<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ActivityPurgeResultData;
use App\Enums\ActivityEventEnum;

/**
 * Writes the outcome of a scheduled `audit:prune` to the activity log, where Settings → General
 * reads the last one.
 */
class RecordActivityPurgeAction
{
    public function execute(bool $isSuccessful, ActivityPurgeResultData $result): void
    {
        activity()
            ->useLog('default')
            ->event(ActivityEventEnum::ActivityPurged->value)
            ->withProperties([
                'is_successful' => $isSuccessful,
                'deleted_rows' => $result->deletedRows,
                'is_over_limit' => $result->isOverLimit,
            ])
            ->log('Activity log purged');
    }
}
