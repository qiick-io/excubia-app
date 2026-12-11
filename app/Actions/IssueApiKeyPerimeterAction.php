<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\ResourceAccessGovernanceService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/**
 * Issues a delegated key actor and the owner-equivalent profile explicitly
 * approved by the personal key form. Called in the same transaction as the key.
 */
class IssueApiKeyPerimeterAction
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principals,
        private readonly WriteResourceGrantAction $grants,
        private readonly ResourceAccessGovernanceService $governance,
    ) {}

    /** @return array{organisation_id: string, owner_principal_id: string, actor_principal_id: string, ceiling_principal_id: string} */
    public function execute(User $owner, User $creator): array
    {
        $ownerPrincipal = $owner->principal()->useWritePdo()->firstOrFail();
        $boundary = $ownerPrincipal->organisation_id ?? throw new RuntimeException('A personal key requires an organisation membership.');
        $actor = $this->principals->createService('service', $boundary, 'Personal API key actor', $ownerPrincipal, $creator);
        $ceiling = $this->principals->createService('ceiling', $boundary, 'Personal API key ceiling', $ownerPrincipal, $creator);

        $this->governance->withOwnerApprovedCredential($owner, fn () => $this->grants->create(new ResourceGrantData(
            GrantSubjectEnum::Principal,
            $ceiling->id,
            $boundary,
            ResourceRegistryService::OWNER_EQUIVALENT,
            new ResourceScopeData('boundary'),
            ResourceRegistryService::FOLLOW_OWNER,
            GrantEffectEnum::Allow,
        ), isProvisioning: true));

        return [
            'organisation_id' => $boundary,
            'owner_principal_id' => $ownerPrincipal->id,
            'actor_principal_id' => $actor->id,
            'ceiling_principal_id' => $ceiling->id,
        ];
    }
}
