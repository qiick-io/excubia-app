<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a push from excubia-core by its project token (`Authorization: Bearer`), never
 * by a user session. The project is stored in the request attribute `project`.
 * Uses the project's resolution from the push limiter and checks its body budget before ingest.
 */
class AuthenticateProjectTokenMiddleware
{
    private const int BODY_UNIT_BYTES = 64 * 1024;

    private const int BODY_UNITS_PER_REQUEST = 4;

    private const int BODY_BUDGET_SECONDS = 60;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->attributes->get(Project::class);

        if (! $project instanceof Project) {
            return response()->json(['message' => 'Missing, unknown or revoked project token.'], Response::HTTP_UNAUTHORIZED);
        }

        if (! $project->is_enabled) {
            return response()->json(['message' => 'This project is disabled in Excubia.'], Response::HTTP_FORBIDDEN);
        }

        // Before the size check, so RecordIngestRejectionMiddleware counts a 413 for the project.
        $request->attributes->set('project', $project);

        $bodyBytes = strlen($request->getContent());
        $maxKilobytes = config()->integer('excubia.push_max_kilobytes');
        $maxBytes = $maxKilobytes * 1024;

        if ($bodyBytes > $maxBytes) {
            return response()->json(['message' => 'The body is larger than '.$maxKilobytes.' KB.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $budget = max(
            (int) ceil($maxBytes / self::BODY_UNIT_BYTES),
            config()->integer('excubia.push_requests_per_minute') * self::BODY_UNITS_PER_REQUEST,
        );
        $cost = max(1, (int) ceil($bodyBytes / self::BODY_UNIT_BYTES));
        $key = 'excubia-push-body:project:'.$project->id;

        // Check the increment too so concurrent requests cannot each spend the same budget.
        if (RateLimiter::tooManyAttempts($key, $budget) || RateLimiter::increment($key, self::BODY_BUDGET_SECONDS, $cost) > $budget) {
            return response()->json(
                ['message' => 'Too Many Attempts.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))],
            );
        }

        return $next($request);
    }
}
