<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\BrowserSessionVerificationService;
use Closure;
use Illuminate\Http\Request;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Symfony\Component\HttpFoundation\Response;

/** Handles the package callback before guest redirect only for a signed-in browser's own confirmation state. */
class ConfirmBrowserSessionSsoMiddleware
{
    public function __construct(private readonly AuthorizationCodeFlowService $flow) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $state = $request->session()->get(BrowserSessionVerificationService::OIDC_STATE);
        $user = $request->user();

        if (! $request->routeIs('oidc.callback') || ! $user instanceof User
            || ! is_string($state) || $request->query('state') !== $state) {
            return $next($request);
        }

        $request->session()->forget(BrowserSessionVerificationService::OIDC_STATE);

        try {
            $identity = $this->flow->handleCallback($request);
            $isSameAccount = $user->identities()->where('issuer', $identity->issuer)->where('subject', $identity->subject)->exists();
        } catch (OidcException) {
            $isSameAccount = false;
        }

        if (! $isSameAccount) {
            return redirect()->route('browser-sessions.index')->withErrors(['sso' => __('Could not confirm your sign-in. Try again.')]);
        }

        $request->session()->passwordConfirmed();

        return redirect()->route('browser-sessions.index');
    }
}
