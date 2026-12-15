<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;

/** Records package actions with Excubia's activity log and durable public actor ids. */
final class McpOAuthAuditService implements AuditLoggerContract
{
    /** @param array<string, scalar|list<scalar>|null> $properties */
    public function record(string $event, ?Authenticatable $causer, ?string $grantId, array $properties): void
    {
        $user = $causer instanceof User ? $causer : null;

        activity('mcp-oauth')->event($event)->causedBy($user)
            ->withProperties([
                ...$properties,
                ...($grantId === null ? [] : ['grant_id' => $grantId]),
                ...($user === null ? [] : ['user_public_id' => $user->public_id]),
            ])
            ->log($event);
    }
}
