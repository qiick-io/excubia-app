<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\ApiKeyScopeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AiToolWriteGateService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\McpOAuth\Contracts\ConsentProviderContract;
use Qiick\McpOAuth\Data\ClientInfoData;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\ConsentOptionData;
use Qiick\McpOAuth\Data\ConsentOptionsData;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Confines client access to the owner's organisation and explicitly selected tool scopes. */
final readonly class McpOAuthConsentService implements ConsentProviderContract
{
    public function __construct(private PrincipalDirectoryContract $principals, private AiToolWriteGateService $writes) {}

    public function options(Request $request, Authenticatable $user, ClientInfoData $client): ConsentOptionsData
    {
        $organisationId = $this->organisation($user);
        $organisationName = $organisationId === null ? null : Organisation::query()->useWritePdo()->whereKey($organisationId)->value('name');
        $hasOrganisation = $organisationId !== null && is_string($organisationName);
        $grantableScopes = $hasOrganisation && $user instanceof User ? $this->availableScopes($user) : [];

        return (new ConsentOptionsData(
            scopes: array_map(
                static fn (ApiKeyScopeEnum $scope): ConsentOptionData => new ConsentOptionData(
                    $scope->value, $scope->value, in_array($scope->value, $grantableScopes, true),
                ),
                ApiKeyScopeEnum::cases(),
            ),
            roles: [],
            resources: [],
            isResourceSelectionRequired: false,
            canGrant: $grantableScopes !== [],
            organisations: $hasOrganisation ? [new ConsentOptionData($organisationId, $organisationName, true)] : [],
            consentVersion: '1',
            effectiveAccessUrl: route('passport.authorizations.effective-access', absolute: false),
        ))->limitScopesTo($client->requestedProductScopes);
    }

    public function validate(Request $request, Authenticatable $user, ConsentDecisionData $decision): void
    {
        $organisationId = $this->organisation($user);

        if (! $user instanceof User || $organisationId === null || $decision->organisationId !== $organisationId
            || $decision->scopes === [] || array_diff($decision->scopes, $this->availableScopes($user)) !== []
            || $decision->role !== null || $decision->hasAllResources || $decision->resources !== []) {
            throw new AccessDeniedHttpException('Your current permissions cannot authorize this connection.');
        }
    }

    public function organisation(Authenticatable $user): ?string
    {
        if (! $user instanceof User || ! $user->is_active) {
            return null;
        }

        $principal = $user->principal()->useWritePdo()->first();

        return $principal !== null && $principal->organisation_id === $user->organisation_id
            && $this->principals->isActive($principal->id) ? $principal->organisation_id : null;
    }

    /** @return list<string> */
    private function availableScopes(User $user): array
    {
        $isWriteEnabled = $this->writes->isMcpWriteEnabled();

        return array_values(array_map(
            static fn (ApiKeyScopeEnum $scope): string => $scope->value,
            array_filter(
                ApiKeyScopeEnum::scopesCreatorMayGrant($user),
                static fn (ApiKeyScopeEnum $scope): bool => ! $scope->isWrite() || $isWriteEnabled,
            ),
        ));
    }
}
