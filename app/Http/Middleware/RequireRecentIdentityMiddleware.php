<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Qiick\Access\StepUp\StepUpProtectionService;
use Symfony\Component\HttpFoundation\Response;

/** Keeps the named page redirect while interactive callers get the shared dialog challenge. */
final readonly class RequireRecentIdentityMiddleware
{
    public function __construct(private StepUpProtectionService $protection) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->protection->hasRecentConfirmation($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->headers->has('X-Inertia')) {
            return response()->json([
                'code' => 'identity_confirmation_required',
                'context' => 'recent',
                'purpose' => $request->route()?->getName(),
            ], 423)->header('Cache-Control', 'no-store');
        }

        $request->session()->put('url.intended', '/'.ltrim($request->getRequestUri(), '/'));

        return to_route('password.confirm')->header('Cache-Control', 'no-store');
    }
}
