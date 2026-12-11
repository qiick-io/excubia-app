<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProjectVisibilityEnum;
use App\Models\Principal;
use App\Models\Role;
use App\Services\ProjectPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Installs Excubia's reviewed baseline for one organisation. Stable source
 * slots make reruns idempotent and preserve deliberate revocation.
 */
class ProvisionOrganisationAccessAction
{
    public function __construct(
        private readonly WriteResourceGrantAction $grants,
        private readonly PrincipalDirectoryContract $principals,
    ) {}

    public function execute(string $organisationId): void
    {
        DB::transaction(function () use ($organisationId): void {
            $this->grant($organisationId, 1, 'excubia.member', ProjectPerimeterService::PROJECT, ProjectPerimeterService::VISIBILITY_BUNDLE, 1, [
                'excubia.visibility' => ['version' => 1, 'operator' => 'equals', 'value' => ProjectVisibilityEnum::Everyone->value],
            ]);
            $this->grant($organisationId, 2, 'excubia.super-admin', ProjectPerimeterService::PROJECT, ProjectPerimeterService::VISIBILITY_BUNDLE, 1);
            $this->grant($organisationId, 3, 'excubia.api-key', ProjectPerimeterService::PROJECT, ProjectPerimeterService::VISIBILITY_BUNDLE, 1);
            $this->grant($organisationId, 4, 'excubia.member', ProjectPerimeterService::MCP, 'read');
            $this->grant($organisationId, 5, 'excubia.member', ProjectPerimeterService::MCP, 'write');
            $this->grant($organisationId, 6, 'excubia.api-key', ProjectPerimeterService::MCP, 'read');
            $this->grant($organisationId, 7, 'excubia.api-key', ProjectPerimeterService::MCP, 'write');
            $this->grant($organisationId, 8, 'excubia.scheduler', ProjectPerimeterService::PROJECT, 'maintain');

            if (! Principal::query()->where('organisation_id', $organisationId)->where('type', 'scheduler')->exists()) {
                $this->principals->createService('scheduler', $organisationId, 'Excubia scheduler');
            }
        });
    }

    public function grantAdminRole(string $organisationId, Role $role): void
    {
        $this->grants->create(new ResourceGrantData(
            GrantSubjectEnum::Role,
            $role->public_id,
            $organisationId,
            ProjectPerimeterService::PROJECT,
            new ResourceScopeData('boundary'),
            ProjectPerimeterService::VISIBILITY_BUNDLE,
            GrantEffectEnum::Allow,
            bundleVersion: 1,
            source: 'excubia.baseline',
            sourcePublicId: $organisationId,
            sourceSlot: 9,
            sourceRevision: 1,
        ), isProvisioning: true);
    }

    /** @param array<string, mixed> $constraints */
    private function grant(string $organisationId, int $slot, string $audience, string $resource, string $action, ?int $bundle = null, array $constraints = []): void
    {
        $this->grants->create(new ResourceGrantData(
            GrantSubjectEnum::Audience,
            $audience,
            $organisationId,
            $resource,
            new ResourceScopeData('boundary'),
            $action,
            GrantEffectEnum::Allow,
            $constraints,
            bundleVersion: $bundle,
            source: 'excubia.baseline',
            sourcePublicId: $organisationId,
            sourceSlot: $slot,
            sourceRevision: 1,
        ), isProvisioning: true);
    }
}
