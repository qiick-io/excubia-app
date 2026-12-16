<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Mcp\McpOAuthProviderStepUpService;
use App\Services\Mcp\McpOAuthStepUpService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Completes a grant-specific confirmation before the ordinary OIDC login callback. */
final readonly class ConfirmMcpOAuthSsoMiddleware
{
    public function __construct(private McpOAuthProviderStepUpService $provider, private McpOAuthStepUpService $stepUp) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $context = $request->session()->get(McpOAuthProviderStepUpService::SESSION_KEY);
        if (! $request->routeIs('oidc.callback') || ! is_array($context) || ! is_string($context['state'])
            || $request->query('state') !== $context['state']) {
            return $next($request);
        }

        $request->session()->forget(McpOAuthProviderStepUpService::SESSION_KEY);
        try {
            $user = $this->stepUp->browserUser($request, $request->user());
            $authenticationTime = $this->provider->authenticationTime($request, $user, $context['startedAt']);
            $isConfirmed = $authenticationTime !== null && $this->stepUp->recordProviderConfirmation(
                $request, $user, $context['purpose'], $context['target'], $context['attempt'], $authenticationTime,
            );
        } catch (HttpExceptionInterface) {
            $isConfirmed = false;
        }

        return response()->view('oauth.step-up-return', ['attempt' => $context['attempt'], 'isConfirmed' => $isConfirmed]);
    }
}
