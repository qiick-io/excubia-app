<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\ApiKeys\ScopeSetData;
use Qiick\McpOAuth\Http\Middleware\McpBearerAuthenticationMiddleware;
use Qiick\McpOAuth\Http\Middleware\McpChallengeMiddleware;
use Qiick\McpOAuth\McpOAuthServer;
use Symfony\Component\HttpFoundation\Response;

/** Adds OAuth to the MCP door while preserving the original API key limits and errors. */
final readonly class AuthenticateMcpMiddleware
{
    private const int JWT_SEGMENT_SEPARATORS = 2;

    private const int RATE_LIMIT_WINDOW_SECONDS = 60;

    private const string RATE_LIMIT_POLICY = 'excubia-mcp-oauth';

    public function __construct(private McpOAuthServer $oauth, private AuthenticateApiKeyMiddleware $apiKeys) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->oauth->isEnabled()) {
            return $this->apiKeys->handle($request, $next);
        }

        return app(McpChallengeMiddleware::class)->handle($request, function (Request $request) use ($next): Response {
            $bearer = $request->bearerToken();
            if ($bearer === null || substr_count($bearer, '.') !== self::JWT_SEGMENT_SEPARATORS) {
                $response = $this->apiKeys->handle($request, $next);
                if (($bearer === null || $bearer === '') && $response->getStatusCode() === 401) {
                    $response->headers->remove('WWW-Authenticate');
                }

                return $response;
            }

            return app(McpBearerAuthenticationMiddleware::class)->handle($request, function (Request $request) use ($next): Response {
                $credential = $request->attributes->get(ApiKey::class);
                $scopes = $request->attributes->get(ScopeSetData::class);
                abort_unless($credential instanceof ApiKey && $scopes instanceof ScopeSetData, 401);

                $limitKey = 'excubia:mcp-oauth:'.$credential->public_id;
                $maximumRequests = config()->integer('api-keys.default_rate_limit_per_minute');
                if ($maximumRequests > 0 && RateLimiter::hit($limitKey, self::RATE_LIMIT_WINDOW_SECONDS) > $maximumRequests) {
                    $retryAfter = RateLimiter::availableIn($limitKey);

                    // Same fields as the push API's throttle (draft-ietf-httpapi-ratelimit-headers-12 §2, §3, §5): w equals Retry-After.
                    return response()->json(['error' => 'temporarily_unavailable'], 429, [
                        'Retry-After' => $retryAfter,
                        'RateLimit-Policy' => '"'.self::RATE_LIMIT_POLICY.'";q='.$maximumRequests.';w='.self::RATE_LIMIT_WINDOW_SECONDS,
                        'RateLimit' => '"'.self::RATE_LIMIT_POLICY.'";a=0;w='.$retryAfter,
                    ]);
                }

                return $this->apiKeys->withCredential($request, $next, $credential, $scopes, ActorKindEnum::OAuthGrant);
            });
        });
    }
}
