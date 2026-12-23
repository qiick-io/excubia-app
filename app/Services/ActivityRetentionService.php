<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Models\Activity;
use Illuminate\Support\Facades\Cache;
use Qiick\Audit\Audit;
use Throwable;

/**
 * Activity log retention (Settings → General) over qiick/laravel-audit, which owns the purge, the
 * age floors and the legal holds.
 */
class ActivityRetentionService
{
    /** The longest age qiick/laravel-audit accepts. */
    public const int MAXIMUM_AGE_DAYS = 365000;

    private const string READINESS_CACHE_KEY = 'excubia:activity-retention-readiness';

    private const int READINESS_CACHE_SECONDS = 60;

    /** The commands that delete activity by hand: AppServiceProvider applies the saved policy to each. */
    public const array PURGE_COMMANDS = ['audit:prune', 'activitylog:clean'];

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /**
     * Puts the saved policy in the config the package reads. The maximum age never goes on
     * `audit.retention_days`: raising that floor makes audit:verify report the gaps of earlier
     * purges as chain breaks.
     */
    public function applyPolicy(): void
    {
        config([
            'audit.retention.keep_latest' => $this->settings->activityKeepLatest(),
            'audit.retention.max_age_days' => $this->settings->activityRetentionDays(),
            'audit.retention.max_rows' => $this->settings->activityMaxRows(),
        ]);
    }

    /**
     * @return array{minimumAgeDays: int, securityMinimumAgeDays: int, securityLogNames: list<string>}
     */
    public function floors(): array
    {
        /** @var non-empty-list<string> $securityLogNames */
        $securityLogNames = config()->array('audit.security_log_names');

        return [
            'minimumAgeDays' => Audit::retentionPolicy()->minimumAgeDays,
            'securityMinimumAgeDays' => Audit::retentionPolicy($securityLogNames[0])->minimumAgeDays,
            'securityLogNames' => $securityLogNames,
        ];
    }

    /**
     * The last scheduled purge, from the entry PurgeActivityLogAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, clearedRows: int|null, hasRemainingWork: bool, isOverLimit: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', ActivityEventEnum::ActivityPurged->value)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');
        $clearedRows = $activity->properties?->get('cleared_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'clearedRows' => is_int($clearedRows) ? $clearedRows : null,
            'hasRemainingWork' => $activity->properties?->get('has_remaining_work') === true,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
        ];
    }

    /**
     * Whether the purge can run with the saved policy, checked at most once a minute. The package
     * skips the scan of the stored hashes here, `audit:check` runs it at deploy.
     *
     * @return array{isReady: bool, problems: list<string>}
     */
    public function readiness(): array
    {
        try {
            return Cache::remember(self::READINESS_CACHE_KEY, self::READINESS_CACHE_SECONDS, fn (): array => $this->checkReadiness());
        } catch (Throwable) {
            // The cache store is part of what is checked: when it fails, the check says so.
            return $this->checkReadiness();
        }
    }

    /** @return array{isReady: bool, problems: list<string>} */
    private function checkReadiness(): array
    {
        $this->applyPolicy();
        $readiness = Audit::readiness();

        return ['isReady' => $readiness->isReady, 'problems' => $readiness->problems];
    }
}
