<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use App\Services\ProjectPerimeterService;
use App\Services\SelfMonitoringService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Qiick\Excubia\Laravel\LocalTelemetryService;

/**
 * Moves the runtime and exception batches the core buffered on this app into the system project
 * (#84), through the same actions as `/api/v1/runtime` and `/api/v1/exceptions`. A batch file is
 * deleted only after it is stored, and its id keeps a retry idempotent. With no enabled system
 * project nothing is claimed, so the buffers wait (capped by the core).
 *
 * Before the drain, the `server` and `health` samples of this machine are appended to the
 * runtime buffer when those types are on (#220), so they are stored in the same run, as
 * `excubia:push-runtime` sends them in a monitored app.
 */
class StoreSystemTelemetryAction
{
    public function __construct(
        private SelfMonitoringService $selfMonitoring,
        private LocalTelemetryService $telemetry,
        private StorePushedRuntimeAction $storeRuntime,
        private StorePushedExceptionsAction $storeExceptions,
    ) {}

    /**
     * @return array{runtime: int, exceptions: int} batches stored
     */
    public function execute(): array
    {
        $project = app(ProjectPerimeterService::class)->scheduledProjects()->where('is_system', true)->where('is_enabled', true)->first();
        $application = app();

        if ($project === null || ! $this->selfMonitoring->hasValidConfiguration($application)) {
            return ['runtime' => 0, 'exceptions' => 0];
        }

        $stored = $this->telemetry->drain(
            $application,
            $this->selfMonitoring->options($application),
            fn (string $batchId, array $aggregates): bool => $this->storeRuntime->execute($project, $batchId, $aggregates),
            fn (string $batchId, array $groups): bool => $this->storeExceptions->execute($project, $batchId, $groups),
            shouldSample: $this->selfMonitoring->isEnabled(),
            at: CarbonImmutable::instance(Date::now())->utc(),
        );

        return ['runtime' => $stored->runtime, 'exceptions' => $stored->exceptions];
    }
}
