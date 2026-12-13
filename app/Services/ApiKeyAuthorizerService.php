<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Closure;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\ResourceRestrictionsData;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;

/**
 * Excubia's rules on top of qiick/laravel-api-keys (fleet ceiling): a key acts as its owner, so it
 * works only while the owner is an active user with an active principal, and each scope only
 * while the owner is still assigned the permissions that scope needs (checked on every request;
 * the super-admin grant never counts behind a key).
 *
 * Also the scope vocabulary: the values of {@see ApiKeyScopeEnum}. Excubia stores no resource
 * restrictions, so a key that carries some is refused rather than trusted (fail closed).
 */
class ApiKeyAuthorizerService implements KeyAuthorizerContract, ScopeVocabularyContract
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principals,
        private readonly TeamContextContract $teams,
    ) {}

    public function authorizeActor(ApiKeyRecordContract $record, KeyContextData $context): AuthorizationDecisionData
    {
        return $record instanceof ApiKey && $this->isOwnerActive($record)
            ? AuthorizationDecisionData::allow()
            : AuthorizationDecisionData::deny('The API key owner is no longer active.');
    }

    /** Reused by the saved-key summary to deny access for an inactive binding. */
    public function isOwnerActive(ApiKey $record): bool
    {
        // A soft-deleted owner is hidden by the relation's default scope: it reads as inactive.
        $owner = $record->owner;

        // The principal must be the owner's own `user` principal: two independent foreign keys
        // could otherwise pair an active user with someone else's (or a stale) principal. Only the
        // exact `user` type passes, so an unknown stored type denies (401). The directory then
        // checks the principal's whole owner chain (deactivated, expired, unlinked).
        $principal = $record->ownerPrincipal;
        $isOwnersPrincipal = $principal->type === 'user'
            && $principal->user_id === $record->owner_id
            && $principal->organisation_id === $record->organisation_id;

        return $owner !== null && $owner->is_active && $isOwnersPrincipal && $this->principals->isActive($record->owner_principal_id);
    }

    /**
     * The required scope was already checked against the narrowed set: nothing more to decide.
     */
    public function authorizeScopes(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::allow();
    }

    public function authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        $scope = $required === null ? null : ApiKeyScopeEnum::tryFrom($required->value());

        return $record instanceof ApiKey && ($required === null || $scope !== null)
            && $this->allowsMcp($record, $scope?->isWrite() === true)
            ? AuthorizationDecisionData::allow()
            : AuthorizationDecisionData::deny('The credential perimeter does not authorize this request.');
    }

    /**
     * @param  list<string>  $knownScopes
     * @return list<string>
     */
    public function scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContextData $context): array
    {
        return $record instanceof ApiKey ? $this->availableOwnerScopes($record, $knownScopes) : [];
    }

    /**
     * @param  list<string>  $knownScopes
     * @return list<string>
     */
    public function availableOwnerScopes(ApiKey $record, array $knownScopes): array
    {
        if (! $record->owner instanceof User) {
            return [];
        }

        $owner = $record->owner;

        // The owner's assigned permissions only, read fresh: a key never inherits the super-admin
        // grant (qiick/laravel-access design §6). The same rule issuance and rotation apply.
        return $this->inCredentialOrganisation($record, fn (): array => array_values(array_intersect(
            $knownScopes,
            array_column(ApiKeyScopeEnum::scopesCreatorMayGrant($owner), 'value'),
        )));
    }

    public function allowsMcp(ApiKey $record, bool $isWrite): bool
    {
        return $this->inCredentialOrganisation($record, fn (): bool => app(ProjectPerimeterService::class)->allowsMcp($record, $isWrite));
    }

    /**
     * The authenticator calls these permission checks after verifying the key and its owner.
     * Owner roles and Access grants must be read in the issuing organisation.
     *
     * @template Result
     *
     * @param  Closure(): Result  $authorize
     * @return Result
     */
    private function inCredentialOrganisation(ApiKey $key, Closure $authorize): mixed
    {
        $previousTeam = $this->teams->currentId();

        if ($key->organisation_id === $previousTeam) {
            return $authorize();
        }

        try {
            $this->teams->switchTo($key->organisation_id);

            return $authorize();
        } finally {
            $this->teams->switchTo($previousTeam);
        }
    }

    /**
     * Empty: the package applies the row's own limits, with Excubia's default per minute.
     *
     * @return list<never>
     */
    public function rateLimit(ApiKeyRecordContract $record, KeyContextData $context): array
    {
        return [];
    }

    public function authorizeResources(ApiKeyRecordContract $record, ResourceRestrictionsData $resources, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::deny('Excubia keys carry no resource restrictions.');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return ApiKeyScopeEnum::values();
    }

    public function contains(string $value): bool
    {
        return ApiKeyScopeEnum::tryFrom($value) !== null;
    }
}
