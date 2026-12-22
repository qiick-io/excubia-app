<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Models\Activity;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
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

    private const int LOCK_CHECK_SECONDS = 5;

    /** The commands that delete activity: AppServiceProvider applies the saved policy to each. */
    public const array PURGE_COMMANDS = ['audit:prune', 'activitylog:clean'];

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /**
     * Puts the saved policy in the config the package reads. The maximum age goes on each log that
     * has rows, never on `audit.retention_days`: raising that floor makes audit:verify report the
     * gaps of earlier purges as chain breaks.
     */
    public function applyPolicy(): void
    {
        $maximumAgeDays = $this->settings->activityRetentionDays();
        $logs = [];

        foreach (Activity::query()->toBase()->distinct()->pluck('log_name') as $logName) {
            $logName = strtolower(trim((string) $logName));

            if ($logName !== '') {
                $logs[$logName] = ['max_age_days' => max($maximumAgeDays, Audit::retentionPolicy($logName)->minimumAgeDays)];
            }
        }

        config(['audit.retention' => [
            'keep_latest' => $this->settings->activityKeepLatest(),
            'max_rows' => $this->settings->activityMaxRows(),
            'logs' => $logs,
        ]]);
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
     * The last scheduled purge, from the entry RecordActivityPurgeAction wrote; null before the first.
     *
     * @return array{at: string|null, isSuccessful: bool, deletedRows: int|null, isOverLimit: bool}|null
     */
    public function lastPurge(): ?array
    {
        $activity = Activity::query()->where('event', ActivityEventEnum::ActivityPurged->value)->latest('created_at')->latest('id')->first();

        if (! $activity instanceof Activity) {
            return null;
        }

        $deletedRows = $activity->properties?->get('deleted_rows');

        return [
            'at' => $activity->created_at?->toIso8601String(),
            'isSuccessful' => $activity->properties?->get('is_successful') === true,
            'deletedRows' => is_int($deletedRows) ? $deletedRows : null,
            'isOverLimit' => $activity->properties?->get('is_over_limit') === true,
        ];
    }

    /**
     * Takes and releases a lock in the default cache store, which the purge cannot run without.
     * Nothing else is checked: `audit:check` also scans the activity table, so it stays a deploy check.
     *
     * @return array{store: string, isAvailable: bool}
     */
    public function purgeLock(): array
    {
        return ['store' => config()->string('cache.default'), 'isAvailable' => $this->canTakeSharedLock()];
    }

    private function canTakeSharedLock(): bool
    {
        // shortcut: a failover store backed by one of these is not detected, audit:check refuses it at deploy.
        if (Cache::getStore() instanceof ArrayStore || Cache::getStore() instanceof NullStore) {
            return false;
        }

        try {
            return Cache::lock('excubia:activity-purge-check:'.Str::uuid(), self::LOCK_CHECK_SECONDS)->get(static fn (): bool => true) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
