<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\FindingDismissalData;
use App\Enums\ActivityEventEnum;
use App\Enums\FindingEventEnum;
use App\Enums\SeverityEnum;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use App\Services\FindingLifecycleService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Records a user's dismissal or restoration. The dismissal captures the current finding state
 * so a later report can resurface it when the severity or affected details change.
 */
class UpdateFindingDismissalAction
{
    public function __construct(private FindingLifecycleService $lifecycle) {}

    public function execute(Finding $finding, User $actor, ?FindingDismissalData $dismissal): Finding
    {
        return DB::transaction(function () use ($finding, $actor, $dismissal): Finding {
            // Report ingestion takes the same project lock before reading or changing findings.
            $project = Project::query()->lockForUpdate()->findOrFail($finding->project_id);
            $finding = $project->findings()->findOrFail($finding->id);
            $now = Date::now();
            $kind = $dismissal === null ? $finding->dismissed_kind : $dismissal->kind;
            $until = $dismissal?->until?->toDateString();

            if ($dismissal === null) {
                $finding->clearDismissal();
            } else {
                $finding->forceFill([
                    'dismissed_at' => $now,
                    'dismissed_until' => $until,
                    'dismissed_kind' => $dismissal->kind,
                    'dismissed_reason' => $dismissal->reason,
                    'dismissed_severity' => SeverityEnum::from($finding->severity),
                    'dismissed_details_hash' => $this->lifecycle->materialDetailsHash($finding->finding),
                    'dismissed_by_user_id' => $actor->id,
                ]);
            }

            $finding->save();

            $finding->events()->create([
                'event' => $dismissal === null ? FindingEventEnum::Undismissed : FindingEventEnum::Dismissed,
                'user_id' => $actor->id,
                'dismissal_kind' => $kind,
                'reason' => $dismissal?->reason,
                'until' => $until,
                'occurred_at' => $now,
            ]);

            // Also in the activity log (#431), on the project (see MuteAlertAction); the reason
            // stays in the finding's own history.
            $event = $dismissal === null ? ActivityEventEnum::FindingRestored : ActivityEventEnum::FindingDismissed;
            activity()
                ->performedOn($project)
                ->causedBy($actor)
                ->event($event->value)
                ->withProperties(['finding_id' => $finding->public_id, 'check_id' => $finding->check_id, 'dismissal_kind' => $kind?->value, 'until' => $until])
                ->log($event->value);

            return $finding;
        });
    }
}
