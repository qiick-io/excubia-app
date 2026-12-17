<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Closure;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;

/** Runs verified super-admin group writes and their confirmation checks in the instance team. */
final readonly class UserGroupWriteBoundaryService
{
    public function __construct(
        private TeamContextContract $teams,
        private EffectivePermissionResolver $permissions,
    ) {}

    /** @template TResult
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function run(User $actor, bool $isInstance, Closure $operation): mixed
    {
        if (! $isInstance || ! $this->permissions->isActorSuperAdmin($actor)) {
            return $operation();
        }

        $previousTeam = $this->teams->currentId();
        $this->teams->switchTo(null);

        try {
            return $operation();
        } finally {
            $this->teams->switchTo($previousTeam);
        }
    }
}
