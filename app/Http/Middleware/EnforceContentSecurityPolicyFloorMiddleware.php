<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Security\CspMode;
use Qiick\HttpBasics\Security\SecurityHeadersPolicy;
use Symfony\Component\HttpFoundation\Response;

/** Applies non-negotiable CSP directives alongside the package's document and asset policies. */
class EnforceContentSecurityPolicyFloorMiddleware
{
    private const string FLOOR = "object-src 'none'; base-uri 'none'; frame-ancestors 'none'";

    public function __construct(private readonly SecurityHeadersPolicy $policy) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->policy->enabled || ! in_array($this->policy->cspMode, [CspMode::Enforce, CspMode::Both], true)) {
            return $response;
        }

        $header = 'Content-Security-Policy';
        $value = $response->headers->has($header) ? self::FLOOR : "default-src 'none'; ".self::FLOOR;

        // Browsers enforce every delivered policy. Appending the floor preserves
        // nonces and specialised asset restrictions while tightening their result.
        $response->headers->set($header, $value, replace: false);

        return $response;
    }
}
