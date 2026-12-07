<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;

/** Records package actions with Excubia's normal activity-log attribution. */
final class McpOAuthAuditService implements AuditLoggerContract
{
    public function record(string $event, ?Authenticatable $causer, ?string $grantId, array $properties): void
    {
        activity('mcp-oauth')->event($event)->causedBy($causer instanceof User ? $causer : null)
            ->withProperties(['grant_id' => $grantId, ...$properties])->log($event);
    }
}
