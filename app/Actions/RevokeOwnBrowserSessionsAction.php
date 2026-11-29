<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Ends one or all of the actor's browser sessions and records the settings action. */
class RevokeOwnBrowserSessionsAction
{
    public function __construct(private readonly RevokeBrowserSessionsAction $revoke) {}

    public function execute(User $actor, ?string $publicId): int
    {
        return DB::transaction(function () use ($actor, $publicId): int {
            $revokedCount = $this->revoke->execute($actor->id, onlyPublicId: $publicId);

            if ($revokedCount > 0) {
                activity('auth')->causedBy($actor)->event(ActivityEventEnum::BrowserSessionsRevoked->value)
                    ->withProperties(['revoked_count' => $revokedCount])
                    ->log('Browser sessions revoked from settings');
            }

            return $revokedCount;
        });
    }
}
