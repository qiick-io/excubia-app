<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Points a deprecated unversioned push path at its `/api/v1` replacement with
 * `Link: </api/v1/…>; rel="successor-version"` (RFC 5829, RFC 8288), next to the
 * `rel="deprecation"` link of SetDeprecationHeadersMiddleware, so a client learns the new
 * path from any response, errors included. The value is appended so other links survive.
 */
final class AddSuccessorVersionLinkMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $successorPath): Response
    {
        $response = $next($request);
        $response->headers->set('Link', '<'.$successorPath.'>; rel="successor-version"', false);

        return $response;
    }
}
