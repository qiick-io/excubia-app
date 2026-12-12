<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyRepositoryService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\AuthenticationResultData;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Enums\KeyRejectionCodeEnum;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\Http\BearerTokenService;
use Qiick\ApiKeys\Http\KeyContextService;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\Audit\AuditContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a request by a personal API key (#315, #351) as `Authorization: Bearer <token>`,
 * bound to the dedicated `api_key` guard (never the `web` session guard). Use with the scope the
 * route needs, or omit it on the MCP transport so individual tools check their own scopes.
 *
 * qiick/laravel-api-keys does the work: the failed-attempt brake per client IP, lookup by the
 * public prefix and `hash_equals` on SHA-256 of the full token (and the previous hash inside the
 * rotation grace window), revocation and expiry, the owner's state and permissions
 * ({@see ApiKeyAuthorizerService}), IP allowlist, scopes, rate limits and the usage
 * stamp. Every refusal is its RFC 6750-shaped fleet JSON.
 */
class AuthenticateApiKeyMiddleware
{
    public function __construct(
        private readonly ApiKeyAuthenticationService $authenticator,
        private readonly BearerTokenService $bearerTokenExtractor,
        private readonly ApiKeyRepositoryService $keys,
        private readonly TokenCodecService $codec,
        private readonly ClockContract $clock,
        private readonly TeamContextContract $teams,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     * @param  string|null  $scope  an ApiKeyScopeEnum value the key must carry, if specified
     */
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $requiredScope = $scope === null ? null : ScopeData::tryFromString($scope);

        if ($scope !== null && $requiredScope === null) {
            return ApiKeyRejectionException::noUsableScopes()->render();
        }

        $previousTeam = $this->teams->currentId();

        try {
            $authentication = $this->authenticate($request, $requiredScope, $previousTeam);
        } catch (ApiKeyRejectionException $rejection) {
            return $rejection->render();
        }

        /** @var ApiKey $apiKey the repository only returns Excubia's own rows */
        $apiKey = $authentication->record;

        return $this->withCredential($request, $next, $apiKey, $authentication->grantedScopes, ActorKindEnum::ApiKey);
    }

    /** @param Closure(Request): Response $next */
    public function withCredential(Request $request, Closure $next, ApiKey $apiKey, ScopeSetData $scopes, ActorKindEnum $kind): Response
    {
        $previousTeam = $this->teams->currentId();
        $owner = $apiKey->owner;

        // The authorizer already refused a key without an active owner; never bind a null user.
        if ($owner === null) {
            return ApiKeyRejectionException::invalidToken()->render();
        }

        // Dedicated `api_key` guard only: the web session guard stays untouched so key auth cannot
        // mint a session. shouldUse makes Auth::user() (and laravel/mcp) resolve the owner; User::
        // getDefaultGuardName() keeps Spatie on `web`. Restore the previous default afterwards.
        $request->attributes->set(ApiKey::class, $apiKey);
        $request->attributes->set(ScopeSetData::class, $scopes);
        Auth::guard('api_key')->setUser($owner);
        $previousGuard = Auth::getDefaultDriver();
        Auth::shouldUse('api_key');
        // The bound API actor: qiick/laravel-access never gives it the super-admin or permission
        // pass of Gate::before, and queued jobs dispatched now carry it.
        AccessContext::enter(new ActorContextData($kind, $owner, $apiKey->public_id));
        // Every activity row written under the key names it (qiick/laravel-audit attribution).
        AuditContext::bindCredential($apiKey->auditActor());

        try {
            if ($apiKey->organisation_id !== $previousTeam) {
                $this->teams->switchTo($apiKey->organisation_id);
            }

            return $next($request);
        } finally {
            if ($this->teams->currentId() !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }

            AccessContext::clear();
            AuditContext::clear();
            Auth::shouldUse($previousGuard);
        }
    }

    /** The unqualified MCP route may select the issuer after a verified binding refusal in the installation fallback. */
    private function authenticate(Request $request, ?ScopeData $requiredScope, string|int|null $currentTeam): AuthenticationResultData
    {
        // Empty and incorrect secrets go through the package's failed-attempt brake as usual.
        $presentedToken = $this->bearerTokenExtractor->fromRequest($request) ?? '';

        try {
            return $this->authenticator->authenticate(
                $presentedToken,
                KeyContextService::fromRequest($request, is_string($currentTeam) ? $currentTeam : null),
                $requiredScope,
            );
        } catch (ApiKeyRejectionException $rejection) {
            // The package returns an uncharged invalid_token only after matching the full secret
            // and finding an unusable binding. A selected non-default team stays binding.
            if ($currentTeam !== Organisation::DEFAULT_ID || $rejection->errorCode() !== KeyRejectionCodeEnum::InvalidToken->value
                || $rejection->shouldCountAsFailedGuess()) {
                throw $rejection;
            }

            $keyPrefix = $this->codec->prefixOf($presentedToken, $this->clock->now());
            $organisationId = $keyPrefix === null ? null : $this->keys->organisationForPrefix($keyPrefix);

            if ($organisationId === null || $organisationId === $currentTeam) {
                throw $rejection;
            }

            return $this->authenticator->authenticate(
                $presentedToken,
                KeyContextService::fromRequest($request, $organisationId),
                $requiredScope,
            );
        }
    }
}
