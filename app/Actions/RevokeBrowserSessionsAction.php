<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\BrowserSession;
use Illuminate\Support\Facades\Date;

/** Ends registered sign-ins, including remember-me restores, across session storage drivers. */
class RevokeBrowserSessionsAction
{
    public function execute(int $userId, ?string $exceptPublicId = null, ?string $onlyPublicId = null): int
    {
        return BrowserSession::query()->usable()
            ->where('user_id', $userId)
            ->when($exceptPublicId !== null, fn ($query) => $query->where('public_id', '!=', $exceptPublicId))
            ->when($onlyPublicId !== null, fn ($query) => $query->where('public_id', $onlyPublicId))
            ->update(['revoked_at' => Date::now()]);
    }
}
