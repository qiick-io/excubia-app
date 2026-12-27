<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ProjectPerimeterService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a push from excubia-core by its project token (`Authorization: Bearer`), never
 * by a user session. The project is stored in the request attribute `project`.
 * Answers 401 for a missing, unknown or revoked token, 403 for a disabled project and 413 for a
 * body above `excubia.push_max_kilobytes`.
 */
class AuthenticateProjectTokenMiddleware
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $project = app(ProjectPerimeterService::class)->ingestProject($request->bearerToken());

        if ($project === null) {
            return response()->json(['message' => 'Missing, unknown or revoked project token.'], Response::HTTP_UNAUTHORIZED);
        }

        if (! $project->is_enabled) {
            return response()->json(['message' => 'This project is disabled in Excubia.'], Response::HTTP_FORBIDDEN);
        }

        // Before the size check, so RecordIngestRejectionMiddleware counts a 413 for the project.
        $request->attributes->set('project', $project);

        if (strlen($request->getContent()) > config('excubia.push_max_kilobytes') * 1024) {
            return response()->json(['message' => 'The body is larger than '.config('excubia.push_max_kilobytes').' KB.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        return $next($request);
    }
}
