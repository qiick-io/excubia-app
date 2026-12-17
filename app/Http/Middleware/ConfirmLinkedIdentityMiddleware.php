<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Settings\StepUpCallbackController;
use App\Services\StepUp\StepUpOidcService;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/** Dispatches only shared confirmation state on the existing registered OIDC callback. */
final readonly class ConfirmLinkedIdentityMiddleware
{
    public function __construct(private StepUpCallbackController $callback, private StepUpService $stepUp) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $state = $request->query('state');

        if (! $request->routeIs('oidc.callback') || ! is_string($state)
            || preg_match('/\A[0-9a-f]{64}\z/D', $state) !== 1
            || ! $request->session()->has(StepUpOidcService::ATTEMPTS.'.'.$state)) {
            return $next($request);
        }

        try {
            return $this->callback->complete($request, $this->stepUp);
        } finally {
            $request->session()->forget(StepUpOidcService::ATTEMPTS.'.'.$state);
        }
    }
}
