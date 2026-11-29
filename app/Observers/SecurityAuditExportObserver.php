<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Activity;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Emits minimal committed audit records for the operator's protected log shipper. */
class SecurityAuditExportObserver implements ShouldHandleEventsAfterCommit
{
    public function created(Activity $activity): void
    {
        if (! in_array($activity->log_name, Config::array('audit.security_log_names'), true)) {
            return;
        }

        $stored = $activity->fresh(['causer', 'subject']);

        if ($stored === null) {
            return;
        }

        $attributes = $stored->getRawOriginal();
        ksort($attributes, SORT_STRING);
        $sourceIp = $stored->properties?->get('ip');

        Log::channel('security-audit')->info('excubia.security_audit', [
            'public_id' => $stored->public_id,
            'request_id' => $stored->request_id,
            'log_name' => $stored->log_name,
            'event' => $stored->event,
            'occurred_at' => $stored->created_at?->toISOString(),
            'causer_type' => $stored->causer_type,
            'causer_public_id' => $this->publicId($stored->causer),
            'subject_type' => $stored->subject_type,
            'subject_public_id' => $this->publicId($stored->subject),
            'source_ip' => filter_var($sourceIp, FILTER_VALIDATE_IP, FILTER_NULL_ON_FAILURE),
            'record_sha256' => hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR)),
        ]);
    }

    /** Some audit subjects have only an internal identifier, which must never leave the database. */
    private function publicId(?Model $model): ?string
    {
        $publicId = $model?->getRawOriginal('public_id');

        return is_string($publicId) && Str::isUuid($publicId) ? $publicId : null;
    }
}
