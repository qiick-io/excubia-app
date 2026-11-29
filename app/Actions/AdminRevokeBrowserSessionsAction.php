<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Records the administrator and scope alongside a browser session revocation. */
class AdminRevokeBrowserSessionsAction
{
    public function __construct(private readonly RevokeBrowserSessionsAction $revoke) {}

    public function execute(User $administrator, ?User $target): void
    {
        DB::transaction(function () use ($administrator, $target): void {
            $revoked = $target === null
                ? $this->revoke->executeForAllUsers()
                : $this->revoke->execute($target->id);
            $activity = activity('auth')->event(ActivityEventEnum::BrowserSessionsRevoked->value)->causedBy($administrator)
                ->withProperties(['scope' => $target === null ? 'all' : 'user', 'revoked_count' => $revoked]);

            if ($target !== null) {
                $activity->performedOn($target);
            }

            $activity->log('Browser sessions revoked by an administrator');
        });
    }
}
