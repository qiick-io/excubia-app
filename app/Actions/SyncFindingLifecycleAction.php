<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\FindingChangesData;
use App\Enums\ActivityEventEnum;
use App\Enums\FindingEventEnum;
use App\Enums\FindingStatusEnum;
use App\Enums\SeverityEnum;
use App\Models\Finding;
use App\Models\HealthReport;
use App\Models\Project;
use App\Services\FindingLifecycleService;
use App\Services\ReportAlertsService;
use App\Services\ReportFindingsService;

/**
 * Moves a project's findings through their lifecycle (#18) with a newly stored report, keyed by
 * core's `fingerprint`: a finding seen for the first time opens, one seen again stays open (or
 * reopens when a report had resolved it), and an open finding missing from the report resolves
 * only when its check really ran in it (ReportFindingsService::ranCheckIds): a standalone CLI
 * push with fewer checks, `--only` / `--skip` or a failed data source leaves it open. Writes one
 * `finding_events` row per transition. Call inside the report's transaction.
 *
 * ponytail: reports are applied in the order they arrive, not by `generatedAt`; a late push of an
 * older scan counts as the newest. Rows an excubia.json ignore rule removes look fixed (core
 * leaves them out of the report). Upgrade path: compare `generated_at` before resolving.
 */
class SyncFindingLifecycleAction
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private ReportFindingsService $findings,
        private FindingLifecycleService $lifecycle,
    ) {}

    public function execute(Project $project, HealthReport $report): FindingChangesData
    {
        $seenAt = $report->received_at;
        $issues = [];

        foreach ($this->findings->issues($report) as $issue) {
            $issues[$this->findings->fingerprint($issue)] = $issue;
        }

        $worstBefore = $this->worstOpenSeverity($project);
        $ranCheckIds = array_fill_keys($this->findings->ranCheckIds($report), true);
        $new = $resolved = [];

        foreach (array_chunk($issues, self::BATCH_SIZE, preserve_keys: true) as $issueBatch) {
            $this->applyIssues($project, $report, $issueBatch, $new);
        }

        foreach ($project->findings()->where('status', FindingStatusEnum::Open->value)->lazyById(self::BATCH_SIZE) as $finding) {
            if (isset($issues[$finding->fingerprint]) || ! isset($ranCheckIds[$finding->check_id])) {
                continue;
            }

            $finding->forceFill(['status' => FindingStatusEnum::Resolved, 'resolved_at' => $seenAt])->save();
            $this->record($finding, FindingEventEnum::Resolved, $report);

            if (count($resolved) < ReportAlertsService::FINDINGS_LIMIT && ! $this->lifecycle->isDismissed($finding)) {
                $resolved[] = $finding->finding;
            }
        }

        return new FindingChangesData($new, $resolved, $worstBefore, $this->worstOpenSeverity($project));
    }

    /**
     * Match only fingerprints in the current report batch and combine unchanged-row writes.
     *
     * @param  array<string, array<string, mixed>>  $issues
     * @param  list<array<string, mixed>>  $new
     */
    private function applyIssues(Project $project, HealthReport $report, array $issues, array &$new): void
    {
        $seenAt = $report->received_at;
        $known = $project->findings()->whereIn('fingerprint', array_keys($issues))->get()->keyBy('fingerprint');
        $unchanged = [];

        foreach ($issues as $fingerprint => $issue) {
            $finding = $known->get($fingerprint);

            if ($finding === null) {
                $finding = $project->findings()->create([
                    'fingerprint' => $fingerprint,
                    // The core schema sets no length: cut to the column (100) so a long id never fails the push.
                    'check_id' => mb_substr((string) $issue['checkId'], 0, 100),
                    'severity' => (string) $issue['severity'],
                    'status' => FindingStatusEnum::Open,
                    'finding' => $issue,
                    'first_seen_at' => $seenAt,
                    'last_seen_at' => $seenAt,
                ]);
                $this->record($finding, FindingEventEnum::Opened, $report);
                $new[] = $issue;

                continue;
            }

            $isReopened = $finding->status === FindingStatusEnum::Resolved;

            if ($isReopened) {
                $finding->forceFill(['status' => FindingStatusEnum::Open, 'resolved_at' => null, 'reopened_count' => $finding->reopened_count + 1]);
                $this->record($finding, FindingEventEnum::Reopened, $report);
            }

            $resurfacingReason = $this->lifecycle->resurfacingReason($finding, $issue);

            if ($resurfacingReason !== null) {
                $this->recordResurfacing($project, $finding, $report, $resurfacingReason);
                $finding->clearDismissal();
            }

            if ($resurfacingReason !== null || ($isReopened && ! $this->lifecycle->isDismissed($finding))) {
                $new[] = $issue;
            }

            // Loose comparison: MySQL hands JSON back with its keys reordered (#136).
            if ($finding->finding != $issue) {
                $finding->forceFill(['severity' => (string) $issue['severity'], 'finding' => $issue]);
            }

            $finding->forceFill(['last_seen_at' => $seenAt]);

            // Most findings of a report are the same as last time: one UPDATE moves them all.
            if (array_keys($finding->getDirty()) === ['last_seen_at']) {
                $unchanged[] = $finding->id;
                $finding->syncOriginal();
            } else {
                $finding->save();
            }
        }

        if ($unchanged !== []) {
            Finding::query()->whereKey($unchanged)->update(['last_seen_at' => $seenAt]);
        }

    }

    private function worstOpenSeverity(Project $project): ?SeverityEnum
    {
        $severities = $project->findings()->active()->whereIn('severity', array_column(SeverityEnum::cases(), 'value'))->distinct()->pluck('severity');

        return $severities->map(SeverityEnum::from(...))->sortBy(fn (SeverityEnum $severity): int => $severity->rank())->first();
    }

    private function record(Finding $finding, FindingEventEnum $event, HealthReport $report): void
    {
        $finding->events()->create(['event' => $event, 'health_report_id' => $report->id, 'occurred_at' => $report->received_at]);
    }

    /** Attribute automatic restoration to the report, reversing the original decision once. */
    private function recordResurfacing(Project $project, Finding $finding, HealthReport $report, string $reason): void
    {
        $finding->events()->create([
            'event' => FindingEventEnum::Resurfaced,
            'health_report_id' => $report->id,
            'dismissal_kind' => $finding->dismissed_kind,
            'reason' => $reason,
            'occurred_at' => $report->received_at,
        ]);

        activity()
            ->performedOn($project)
            ->causedByAnonymous()
            ->event(ActivityEventEnum::FindingResurfaced->value)
            ->withProperties(['finding_id' => $finding->public_id, 'check_id' => $finding->check_id, 'dismissal_kind' => $finding->dismissed_kind?->value, 'reason' => $reason])
            ->log(ActivityEventEnum::FindingResurfaced->value);
    }
}
