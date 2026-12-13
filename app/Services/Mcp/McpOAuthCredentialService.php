<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Models\ApiKey;
use App\Services\ApiKeyAuthorizerService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\GrantAuthorizerContract;
use Qiick\McpOAuth\Contracts\McpCredentialBinderContract;
use Qiick\McpOAuth\Data\AuthorizationDecisionData;
use Qiick\McpOAuth\Data\GrantOperationData;
use Qiick\McpOAuth\Data\GrantRecordData;

/** Meets a client grant with the same live owner and perimeter used by the API key door. */
final readonly class McpOAuthCredentialService implements ApiKeyAuthenticatorContract, GrantAuthorizerContract, McpCredentialBinderContract
{
    public function __construct(
        private ApiKeyAuthorizerService $authorizer,
        private AuthenticateApiKeyMiddleware $apiKeys,
        private TokenCodecService $tokens,
        private ClockContract $clock,
    ) {}

    public function isApiKeyShaped(string $bearer): bool
    {
        return $this->tokens->prefixOf($bearer, $this->clock->now()) !== null;
    }

    public function authenticate(Request $request, string $bearer): object
    {
        $response = $this->apiKeys->handle($request, fn () => response()->noContent());
        $credential = $request->attributes->get(ApiKey::class);

        return $credential instanceof ApiKey ? $credential : throw new HttpResponseException($response);
    }

    public function authorize(Request $request, GrantRecordData $grant, GrantOperationData $requestedOperation): AuthorizationDecisionData
    {
        $binding = $grant->binding;
        if ($binding === null || $binding->organisationId === null) {
            return AuthorizationDecisionData::invalidToken('The grant is no longer available.');
        }

        $credential = ApiKey::query()->useWritePdo()->with(['owner', 'ownerPrincipal'])
            ->where('public_id', $grant->id)->where('credential_kind', CredentialKindEnum::OauthGrant->value)
            ->where('oauth_client_id', $grant->clientId)->where('owner_id', $grant->userIdentifier)
            ->where('organisation_id', $binding->organisationId)->where('owner_principal_id', $binding->principalId)
            ->where('ceiling_principal_id', $binding->ceilingPrincipalId)->where('ceiling_version', $binding->ceilingVersion)
            ->whereNull('revoked_at')->first();

        if ($credential === null || ! $credential->isActive() || ! $this->authorizer->isOwnerActive($credential)
            || ! $this->authorizer->allowsMcp($credential, false)) {
            return AuthorizationDecisionData::invalidToken('The grant is no longer available.');
        }

        $scopes = ScopeSetData::parseStoredExpanded($grant->scopes, $this->authorizer);
        $scopes = $scopes->narrowedTo($this->authorizer->availableOwnerScopes($credential, $scopes->valuesOfferedToAuthorizer()));

        if ($scopes->isEmpty()) {
            return AuthorizationDecisionData::invalidToken('The grant has no available scope.');
        }

        $request->attributes->set(ApiKey::class, $credential);
        $request->attributes->set(ScopeSetData::class, $scopes);

        return AuthorizationDecisionData::allow();
    }

    public function bindGrant(Request $request, GrantRecordData $grant): void
    {
        $credential = $request->attributes->get(ApiKey::class);
        abort_unless($credential instanceof ApiKey && $credential->public_id === $grant->id, 401);

        if ($credential->last_used_at === null || $credential->last_used_at->lte(now()->subMinute())) {
            $credential->forceFill(['last_used_at' => now()])->saveQuietly();
        }
    }

    public function bindApiKey(Request $request, object $apiKey): void
    {
        abort_unless($apiKey instanceof ApiKey, 401);
        $request->attributes->set(ApiKey::class, $apiKey);
    }
}
