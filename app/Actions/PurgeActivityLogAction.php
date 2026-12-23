<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Services\ActivityRetentionService;
use Illuminate\Database\QueryException;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use Throwable;

/**
 * The daily activity log purge: runs qiick/laravel-audit's bounded purge with the saved policy and
 * writes the outcome to the activity log, where Settings → General reads the last one.
 */
class PurgeActivityLogAction
{
    public function __construct(private readonly ActivityRetentionService $retention) {}

    /** @throws Throwable the failure of the purge, once recorded, so the scheduler reports it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = Audit::prune();
        } catch (Throwable $failure) {
            // A query failure is normally a statement at its database timeout (`audit.prune`): the next run continues.
            // The inner rescue reports a failed record, the outer one a failed report: neither replaces $failure.
            rescue(fn () => rescue(fn () => $this->record(null, hasRemainingWork: $failure instanceof QueryException)), report: false);

            throw $failure;
        }

        $this->record($result, $result->hasRemainingWork);
    }

    private function record(?RetentionPurgeResultData $result, bool $hasRemainingWork): void
    {
        activity()
            ->useLog('default')
            ->event(ActivityEventEnum::ActivityPurged->value)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                'cleared_rows' => $result?->clearedContextRows,
                'has_remaining_work' => $hasRemainingWork,
                'is_over_limit' => $result !== null && $result->unmetCaps !== [],
            ])
            ->log('Activity log purged');
    }
}
