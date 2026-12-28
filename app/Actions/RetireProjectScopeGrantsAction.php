<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\ProjectPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Retires every live grant for a project or project group under the same
 * write lock and transaction used to remove its scope target.
 */
class RetireProjectScopeGrantsAction
{
    public function __construct(private readonly WriteResourceGrantAction $grants) {}

    public function execute(string $organisationId, string $kind, string $publicId): void
    {
        AccessAuthorityLockService::acquire(DB::connection());
        $grantIds = DB::table('resource_grants')->where('organisation_id', $organisationId)
            ->where('resource_type', ProjectPerimeterService::PROJECT)->where('scope_kind', $kind)
            ->where('scope_public_id', $publicId)->whereNull('revoked_at')->orderBy('id')->pluck('public_id');

        foreach ($grantIds as $grantId) {
            $this->grants->revoke($grantId, $organisationId, 'target-retired');
        }
    }
}
