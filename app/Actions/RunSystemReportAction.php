<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\HealthReport;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectPerimeterService;
use App\Services\SelfMonitoringService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Excubia\Laravel\LaravelReportService;

/**
 * Runs the excubia-core checks on this Excubia install and stores the report on the system
 * project (#70), through the same action as a pushed report: no HTTP push and no token. A data
 * source that is down becomes a skipped check, as with `excubia check`. The configuration
 * (posture) checks read this running app, as `php artisan excubia:check` does.
 */
class RunSystemReportAction
{
    public function __construct(
        private StorePushedReportAction $storeReport,
        private LaravelReportService $reportService,
    ) {}

    /**
     * @return HealthReport|null null when there is no enabled system project
     */
    public function execute(): ?HealthReport
    {
        $perimeter = app(ProjectPerimeterService::class);
        $actor = app(ActorResolverContract::class)->current();
        $projects = $actor->user instanceof User ? Project::query()->tap(fn ($query) => $perimeter->constrain($query, $actor->user, 'refresh'))
            : $perimeter->scheduledProjects();
        $project = $projects->where('is_system', true)->where('is_enabled', true)->first();

        if ($project === null) {
            return null;
        }

        // The shipped file has the heartbeat and queue thresholds that fit this app's own schedule.
        $ownPath = base_path('excubia.json');
        $report = $this->reportService->report(
            app(),
            is_file($ownPath) ? $ownPath : base_path(SelfMonitoringService::CONFIG_PATH),
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );

        return $this->storeReport->execute($project, (string) Str::uuid(), Date::now(), $report->payload);
    }
}
