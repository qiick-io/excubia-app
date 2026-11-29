<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Revokes other sign-ins and records who used the factor-change offer. */
class RevokeOtherBrowserSessionsAction
{
    public function __construct(private readonly RevokeBrowserSessionsAction $revoke) {}

    public function execute(int $userId, ?string $currentPublicId): void
    {
        DB::transaction(function () use ($userId, $currentPublicId): void {
            $actor = User::query()->findOrFail($userId);
            $revokedCount = $this->revoke->execute($userId, exceptPublicId: $currentPublicId);
            activity('auth')->causedBy($actor)->event(ActivityEventEnum::BrowserSessionsRevoked->value)
                ->withProperties(['revoked_count' => $revokedCount])
                ->log('Other browser sessions revoked');
        });
    }
}
