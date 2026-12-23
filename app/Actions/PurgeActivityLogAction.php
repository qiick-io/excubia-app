<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Services\ActivityRetentionService;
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
            $this->record(null);

            throw $failure;
        }

        $this->record($result);
    }

    private function record(?RetentionPurgeResultData $result): void
    {
        activity()
            ->useLog('default')
            ->event(ActivityEventEnum::ActivityPurged->value)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                'has_remaining_work' => $result !== null && $result->hasRemainingWork,
                'is_over_limit' => $result !== null && $result->unmetCaps !== [],
            ])
            ->log('Activity log purged');
    }
}
