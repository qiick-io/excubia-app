<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Actions\IssueApiKeyPerimeterAction;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use App\Services\ErasureOrchestratorService;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\McpOAuth\Contracts\AccountGrantStoreContract;
use Qiick\McpOAuth\Contracts\AdminGrantOversightContract;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\RevokedGrantHistoryContract;
use Qiick\McpOAuth\Data\AdminGrantFiltersData;
use Qiick\McpOAuth\Data\AdminGrantOverviewData;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\McpOAuth\Data\GrantRecordData;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Services\PendingRevocationsService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakMap;

/** Stores OAuth authorizations on the existing delegated credential perimeter. */
final class McpOAuthGrantService implements AccountGrantStoreContract, AdminGrantOversightContract, GrantCeilingContract, RevokedGrantHistoryContract
{
    /** @var WeakMap<ConsentDecisionData, ApiKey> */
    private WeakMap $pendingCredentials;

    public function __construct(
        private readonly IssueApiKeyPerimeterAction $issuePerimeter,
        private readonly McpOAuthConsentService $consent,
        private readonly EffectivePermissionResolverService $permissions,
    ) {
        $this->pendingCredentials = new WeakMap;
    }

    public function issue(ConsentDecisionData $decision, string $principalId): string
    {
        $owner = User::query()->useWritePdo()->find($decision->userIdentifier);
        if (! $owner instanceof User) {
            throw new AccessDeniedHttpException('The connection owner is unavailable.');
        }

        app(ErasureOrchestratorService::class)->lockLiveUser($owner);
        $this->consent->validate(request(), $owner, $decision);
        $perimeter = $this->issuePerimeter->execute($owner, $owner);

        if ($perimeter['owner_principal_id'] !== $principalId || $perimeter['organisation_id'] !== $decision->organisationId) {
            throw new AccessDeniedHttpException('The connection does not match the approved organisation.');
        }

        $credential = new ApiKey;
        $credential->forceFill([
            ...$perimeter,
            'name' => 'MCP OAuth authorization',
            'owner_id' => $owner->id,
            'created_by' => $owner->id,
            'credential_kind' => CredentialKindEnum::OauthGrant->value,
            'oauth_client_id' => $decision->clientId,
            'scopes' => $decision->scopes,
            // A synthetic prefix outside TokenCodec's namespace cannot authenticate as an API key.
            'key_prefix' => 'oauth_'.Str::random(24),
            'key_hash' => hash('sha256', random_bytes(32)),
            // The schema has no defaults for the digest metadata (laravel-api-keys pre-RC contract).
            'token_version' => TokenCodecService::DEFAULT_TOKEN_VERSION,
            'hash_algorithm' => TokenCodecService::DEFAULT_HASH_ALGORITHM,
            'metadata' => [
                'resource_scopes' => $decision->resourceScopes,
                ...($decision->sensitiveScopes === [] ? [] : ['sensitive_scopes' => $decision->sensitiveScopes]),
            ],
        ])->saveQuietly();
        $this->pendingCredentials[$decision] = $credential;

        return $perimeter['ceiling_principal_id'];
    }

    public function isCeilingForDecision(ConsentDecisionData $decision, string $ceilingPrincipalId): bool
    {
        $credential = $this->pendingCredentials[$decision] ?? null;

        if ($credential === null || $credential->ceiling_principal_id !== $ceilingPrincipalId
            || $credential->scopes !== $decision->scopes) {
            return false;
        }

        $grants = DB::table('resource_grants')->useWritePdo()
            ->where('subject_kind', 'principal')->where('principal_id', $ceilingPrincipalId)
            ->whereNull('revoked_at');

        return (clone $grants)->count() === 1 && $grants->where('organisation_id', $credential->organisation_id)
            ->where('resource_type', ResourceRegistryService::OWNER_EQUIVALENT)
            ->where('scope_kind', 'boundary')->whereNull('scope_public_id')
            ->where('action_kind', 'single')->where('action_key', ResourceRegistryService::FOLLOW_OWNER)
            ->where('effect', 'allow')->whereNull('starts_at')->whereNull('expires_at')->exists();
    }

    public function organisationForDenial(Request $request, Authenticatable $user): ?string
    {
        return $this->consent->organisation($user);
    }

    public function find(string $grantId): ?GrantRecordData
    {
        $credential = $this->credentials()->where('public_id', $grantId)->first();

        return $credential === null ? null : $this->record($credential);
    }

    public function replace(ConsentDecisionData $decision): GrantRecordData
    {
        $credential = $this->pendingCredentials[$decision] ?? throw new AccessDeniedHttpException('No credential was issued for this approval.');
        unset($this->pendingCredentials[$decision]);

        $this->revokeMatching($this->credentials()->where('oauth_client_id', $decision->clientId)
            ->where('owner_id', $decision->userIdentifier)->where('organisation_id', $decision->organisationId)
            ->whereKeyNot($credential->id), RevocationReasonEnum::Reconsent);

        return $this->record($credential);
    }

    public function revoke(string $grantId, ?string $actorIdentifier, RevocationReasonEnum $reason): bool
    {
        return $this->revokeMatching($this->credentials()->where('public_id', $grantId), $reason) === 1;
    }

    public function revokeAllForClient(string $clientId, ?string $actorIdentifier, RevocationReasonEnum $reason): void
    {
        $this->revokeMatching($this->credentials()->where('oauth_client_id', $clientId), $reason);
    }

    public function purgeRevokedBefore(DateTimeImmutable $cutoff): int
    {
        return $this->credentials()->where('revoked_at', '<', $cutoff)->delete();
    }

    public function everAuthorized(array $clientIds): array
    {
        /** @var list<string> $authorized */
        $authorized = $this->credentials()->whereIn('oauth_client_id', $clientIds)->distinct()->pluck('oauth_client_id')->all();

        return $authorized;
    }

    public function activeForUser(Authenticatable $user): array
    {
        return $this->activeAcrossOrganisationsForUser($user);
    }

    public function activeAcrossOrganisationsForUser(Authenticatable $user): array
    {
        return array_values($this->credentials()->where('owner_id', $user->getAuthIdentifier())
            ->whereNull('revoked_at')->get()->map($this->record(...))->all());
    }

    public function revokedForUserSince(Authenticatable $user, DateTimeImmutable $cutoff): array
    {
        return array_values($this->credentials()->where('owner_id', $user->getAuthIdentifier())->where('revoked_at', '>', $cutoff)
            ->orderByDesc('revoked_at')->orderByDesc('id')->get()->map($this->record(...))->all());
    }

    public function canManageOrganisation(Authenticatable $actor, string $organisationId): bool
    {
        return $actor instanceof User && $this->consent->organisation($actor) === $organisationId
            && $this->permissions->isAdmin($actor);
    }

    public function forOrganisation(string $organisationId, AdminGrantFiltersData $filters): AdminGrantOverviewData
    {
        $grants = $this->credentials()->where('organisation_id', $organisationId)
            ->when($filters->user !== null, fn (Builder $query) => $query->whereHas('owner',
                fn (Builder $owner) => $owner->where('public_id', $filters->user)))
            ->when($filters->client !== null, fn (Builder $query) => $query->where('oauth_client_id', $filters->client));
        $active = (clone $grants)->whereNull('revoked_at')->count();
        $revoked = (clone $grants)->whereNotNull('revoked_at')->count();
        $filtered = match ($filters->status) {
            'active' => $grants->whereNull('revoked_at'),
            'revoked' => $grants->whereNotNull('revoked_at'),
            default => $grants,
        };
        $page = $filtered->with('owner')->orderByDesc('created_at')->orderByDesc('id')
            ->forPage($filters->page, AdminGrantFiltersData::pageSize())->get();
        $clientNames = Passport::client()->newQuery()->whereKey($page->pluck('oauth_client_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id');
        $pending = $this->pendingRevocations(array_values($page->pluck('public_id')->all()));

        $summaries = [];
        foreach ($page as $credential) {
            $owner = $credential->owner;
            $clientId = $credential->oauth_client_id ?? '';
            $isRevoked = $credential->revoked_at !== null;
            $isPending = ! $isRevoked && in_array($credential->public_id, $pending, true);
            $clientName = $clientNames->get($clientId);
            $summaries[] = [
                'id' => $credential->public_id,
                'userId' => $owner === null ? '' : $owner->public_id,
                'userName' => $owner?->name,
                'clientId' => $clientId,
                'clientName' => is_string($clientName) ? $clientName : null,
                'status' => $isRevoked ? 'revoked' : 'active',
                'isRevocationPending' => $isPending,
                'canRevoke' => ! $isRevoked && ! $isPending && $owner instanceof User && ! $this->permissions->isSuperAdmin($owner),
                'scopes' => $credential->scopes,
                'authorizedAt' => $credential->created_at?->format(DateTimeInterface::ATOM),
                'revokedAt' => $credential->revoked_at?->format(DateTimeInterface::ATOM),
                'revocationReason' => $credential->revocation_reason,
            ];
        }

        return new AdminGrantOverviewData(
            grants: $summaries,
            total: match ($filters->status) {
                'active' => $active,
                'revoked' => $revoked,
                default => $active + $revoked,
            },
            active: $active,
            revoked: $revoked,
        );
    }

    /**
     * @param  list<string>  $grantIds  already limited to the caller's grant perimeter
     * @return list<string>
     */
    public function pendingRevocations(array $grantIds): array
    {
        return array_values(PendingRevocationsService::query()->whereIn('grant_id', $grantIds)->pluck('grant_id')->all());
    }

    public function findInOrganisation(string $organisationId, string $grantId): ?GrantRecordData
    {
        $credential = $this->credentials()->where('organisation_id', $organisationId)->where('public_id', $grantId)->first();

        return $credential === null ? null : $this->record($credential);
    }

    public function isProtectedUser(string $userIdentifier): bool
    {
        $owner = User::query()->useWritePdo()->find($userIdentifier);

        return ! $owner instanceof User || $this->permissions->isSuperAdmin($owner);
    }

    public function bindingKey(GrantRecordData $grant): string
    {
        return $grant->id;
    }

    /** @return Builder<ApiKey> */
    private function credentials(): Builder
    {
        return ApiKey::query()->useWritePdo()->where('credential_kind', CredentialKindEnum::OauthGrant->value);
    }

    /**
     * @param  Builder<ApiKey>  $credentials
     * @return int how many credentials this conditional update moved from active to revoked
     */
    private function revokeMatching(Builder $credentials, RevocationReasonEnum $reason): int
    {
        return $credentials->whereNull('revoked_at')->update(['revoked_at' => now(), 'revocation_reason' => $reason->value]);
    }

    private function record(ApiKey $credential): GrantRecordData
    {
        /** @var array<string, string> $resourceScopes */
        $resourceScopes = $credential->metadata['resource_scopes'] ?? [];
        /** @var list<string> $sensitiveScopes */
        $sensitiveScopes = $credential->metadata['sensitive_scopes'] ?? [];

        return new GrantRecordData(
            id: $credential->public_id,
            clientId: $credential->oauth_client_id ?? '',
            userIdentifier: (string) $credential->owner_id,
            isRevoked: $credential->revoked_at !== null,
            scopes: $credential->scopes,
            authorizedAt: $credential->created_at?->toDateTimeImmutable(),
            lastUsedAt: $credential->last_used_at?->toDateTimeImmutable(),
            revokedAt: $credential->revoked_at?->toDateTimeImmutable(),
            revocationReason: $credential->revocation_reason === null ? null : RevocationReasonEnum::tryFrom($credential->revocation_reason),
            resourceScopes: $resourceScopes,
            sensitiveScopes: $sensitiveScopes,
        );
    }
}
