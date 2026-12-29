<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RuntimeTypeEnum;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Qiick\Excubia\Configuration\ExcubiaConfigurationLoader;
use Qiick\Excubia\Data\LocalTelemetryOptionsData;
use Qiick\Excubia\Data\RuntimeTypeData;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Laravel\LocalTelemetryService;
use Throwable;

/**
 * Excubia watches its own runtime and exceptions (#84): excubia-core's collectors run on this
 * app with `resources/excubia/self-monitoring.json`, writing to the core's local buffers, which
 * `excubia:system-telemetry` stores on the system project. The project's own `excubia.json` is
 * not used for this, so the core never schedules its HTTP `excubia:push-runtime` here.
 *
 * The runtime types (#219) are not read from that shipped file, which an upgrade overwrites:
 * they come from `EXCUBIA_SELF_MONITORING_TYPES`, else from defaults derived from the installed
 * core, every type the core collects and this app stores, with the chatty `cache` sampled.
 *
 * `server` and `health` are no event types: in a monitored app `excubia:push-runtime` samples
 * them each run. Here `excubia:system-telemetry` does it through the same core services (#220).
 */
class SelfMonitoringService
{
    public const CONFIG_PATH = 'resources/excubia/self-monitoring.json';

    /** `EXCUBIA_SELF_MONITORING_TYPES` value that turns on every available type. */
    public const ALL_TYPES = 'all';

    /**
     * Default sample rates, by core type value: a cache event fires on every read of this app's
     * own heartbeats and settings, so one in ten is kept (counts are scaled back by the rate).
     */
    public const DEFAULT_SAMPLE_RATES = ['cache' => 0.1];

    /** On local disk: see isEnabledAtBoot(). */
    private const BOOT_CACHE_KEY = 'excubia:self-monitoring-at-boot';

    public function __construct(private LocalTelemetryService $telemetry) {}

    public function isEnabled(): bool
    {
        return app(SettingsRepositoryService::class)->isSelfMonitoringEnabled();
    }

    /**
     * isEnabled() for register(), which runs on every boot: each health probe, 404 and minute of
     * `schedule:run`. Read from the database there, it alone would keep a database that suspends
     * when idle awake. So the answer is kept on local disk until the next background interval
     * starts, when the scheduled tasks wake the database anyway. Another server follows a changed
     * switch from then on.
     */
    private function isEnabledAtBoot(): bool
    {
        $intervalSeconds = config()->integer('excubia.background_interval_minutes', 15) * 60;

        try {
            $known = Cache::store('file')->get(self::BOOT_CACHE_KEY);
        } catch (Throwable) {
            $known = null;
        }

        if (is_bool($known)) {
            return $known;
        }

        $isEnabled = $this->isEnabled();

        try {
            Cache::store('file')->put(self::BOOT_CACHE_KEY, $isEnabled, $intervalSeconds - Date::now()->getTimestamp() % $intervalSeconds);
        } catch (Throwable) {
            // An unwritable cache directory costs a query per boot, never the boot.
        }

        return $isEnabled;
    }

    /** Makes this server read the switch again on its next boot. */
    public function forgetBootState(): void
    {
        rescue(fn () => Cache::store('file')->forget(self::BOOT_CACHE_KEY));
    }

    /** Config errors are a no-op; buffer errors during drain must still propagate for retry. */
    public function hasValidConfiguration(Application $application): bool
    {
        try {
            (new ExcubiaConfigurationLoader)->load($application->basePath(self::CONFIG_PATH), $application->basePath());

            return true;
        } catch (InvalidConfigurationException) {
            return false;
        }
    }

    /** Shares the selected wire types and fallback rates between registration and drain. */
    public function options(Application $application): LocalTelemetryOptionsData
    {
        $selected = array_column($this->typeSelection()['types'], 'isEnabled', 'type');
        $enabledTypes = [];

        foreach ($this->availableTypes() as $type) {
            if ($selected[$type->configurationKey]) {
                $enabledTypes[] = $type->value;
            }
        }

        return new LocalTelemetryOptionsData($application->basePath(self::CONFIG_PATH), $enabledTypes, self::DEFAULT_SAMPLE_RATES);
    }

    /**
     * The runtime types the system project can record (the core types this app also stores),
     * which of them are on, and the names of `EXCUBIA_SELF_MONITORING_TYPES` that match none.
     * Names are `excubia.json` keys (`queueWait`, `notifications`); core type values
     * (`notification`) are accepted too.
     *
     * @return array{source: 'default'|'environment', types: list<array{type: string, isEnabled: bool, sampleRate: float}>, unknown: list<string>}
     */
    public function typeSelection(): array
    {
        $configured = trim((string) config('excubia.self_monitoring_types'));
        $names = $configured === '' ? [] : array_values(array_filter(array_map(trim(...), explode(',', $configured)), static fn (string $name): bool => $name !== ''));
        $isDefault = $names === [];
        $isEveryType = in_array(self::ALL_TYPES, $names, true);
        $types = [];
        $matchedNames = [self::ALL_TYPES];

        foreach ($this->availableTypes() as $type) {
            $typeNames = [$type->configurationKey, $type->value];
            $isListed = array_intersect($typeNames, $names) !== [];
            $matchedNames = [...$matchedNames, ...$typeNames];
            $types[] = [
                'type' => $type->configurationKey,
                'isEnabled' => $isDefault || $isEveryType || $isListed,
                'sampleRate' => self::DEFAULT_SAMPLE_RATES[$type->value] ?? 1.0,
            ];
        }

        return [
            'source' => $isDefault ? 'default' : 'environment',
            'types' => $types,
            'unknown' => array_values(array_unique(array_diff($names, $matchedNames))),
        ];
    }

    /**
     * Registers the core's runtime and exception listeners on this app when self-monitoring is on.
     */
    public function register(Application $application): void
    {
        try {
            $isEnabled = $this->isEnabledAtBoot();
        } catch (QueryException) {
            // Before the first migration (install, `artisan migrate`) there is no settings table yet.
            return;
        }

        if (! $isEnabled) {
            return;
        }

        try {
            $this->telemetry->register($application, $this->options($application));
        } catch (InvalidConfigurationException) {
            // An invalid shipped configuration must not break application boot.
        }
    }

    /** @return list<RuntimeTypeData> Core types that the app can store, in the app's order. */
    private function availableTypes(): array
    {
        $coreTypes = array_column($this->telemetry->runtimeTypes(), null, 'value');
        $types = [];

        foreach (RuntimeTypeEnum::cases() as $storedType) {
            if (isset($coreTypes[$storedType->value])) {
                $types[] = $coreTypes[$storedType->value];
            }
        }

        return $types;
    }
}
