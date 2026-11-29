<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Activity;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/** Emits minimal committed audit records for the operator's protected log shipper. */
class SecurityAuditExportObserver implements ShouldHandleEventsAfterCommit
{
    public function created(Activity $activity): void
    {
        if (! in_array($activity->log_name, Config::array('audit.security_log_names'), true)) {
            return;
        }

        Log::channel('security-audit')->info('excubia.security_audit', [
            'public_id' => $activity->public_id,
            'request_id' => $activity->request_id,
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'occurred_at' => $activity->created_at?->toISOString(),
        ]);
    }
}
