<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\RegisterBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Models\BrowserSession;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces expiry and revocation against the original browser sign-in, across
 * Laravel session ID regeneration, storage drivers and remember-me restores.
 */
class EnforceAbsoluteSessionLifetimeMiddleware
{
    public function __construct(
        private readonly RegisterBrowserSessionAction $register,
        private readonly RevokeBrowserSessionsAction $revoke,
    ) {}

    /**
     * Runs after session and cookie setup and before the web guard authenticates.
     *
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException when the presented session is expired, revoked or unregistered
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $session = $request->session();
        $userId = $session->get($guard->getName());
        $publicId = $session->get(BrowserSession::SESSION_KEY);
        $browserSession = $this->resolveBrowserSession($publicId, $userId);

        if ($userId !== null && $browserSession === null) {
            if (is_int($userId) || is_string($userId)) {
                app(StepUpService::class)->invalidateSession((string) $userId, $session->getId());
            }
            $this->forgetRememberCookie($request, $guard);
            $guard->logoutCurrentDevice();
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
            $session->invalidate();
            $session->regenerateToken();
            Inertia::clearHistory();

            throw new AuthenticationException(guards: ['web']);
        }

        $rememberedSession = $this->resolveRememberCookie($request, $guard, $browserSession);

        if ($browserSession === null && $rememberedSession !== null && $guard->user() !== null && $guard->viaRemember()) {
            $browserSession = $rememberedSession;
            $session->put(BrowserSession::SESSION_KEY, $browserSession->public_id);
        }

        if ($browserSession !== null) {
            $now = Date::now()->startOfSecond();

            // Parallel responses can finish out of order. Never move activity backwards or
            // make a concurrent revocation ineffective by saving an older row snapshot.
            BrowserSession::query()->usable()->whereKey($browserSession->getKey())
                ->where('last_activity_at', '<', $now)->update(['last_activity_at' => $now]);
        }

        $response = $next($request);
        $signedInUserId = $session->get($guard->getName());

        if (is_string($signedInUserId) && ctype_digit($signedInUserId)) {
            $signedInUserId = (int) $signedInUserId;
        }

        if ($browserSession !== null && (string) $signedInUserId !== (string) $browserSession->user_id) {
            Inertia::clearHistory();
            $this->revoke->execute($browserSession->user_id, onlyPublicId: $browserSession->public_id);
            $browserSession = null;
        }

        if ($browserSession === null && is_int($signedInUserId)) {
            $this->registerSignIn($request, $guard, $signedInUserId);
        }

        return $response;
    }

    private function registerSignIn(Request $request, SessionGuard $guard, int $userId): void
    {
        $now = Date::now()->startOfSecond();
        $cookie = Cookie::queued($guard->getRecallerName());
        $isRemembered = $cookie !== null && $cookie->getExpiresTime() > $now->getTimestamp();
        $browserSession = $this->register->execute($userId, $now, $request->ip(), $request->userAgent(), $isRemembered);
        $request->session()->put(BrowserSession::SESSION_KEY, $browserSession->public_id);

        if ($isRemembered) {
            // Laravel reads the first three segments. EncryptCookies authenticates the
            // registry UUID along with the rest of the credential before it leaves the app.
            Cookie::queue($cookie->withValue($cookie->getValue().'|'.$browserSession->public_id)
                ->withExpires(min($cookie->getExpiresTime(), $browserSession->expires_at->getTimestamp())));
        }
    }

    private function resolveBrowserSession(mixed $publicId, mixed $userId): ?BrowserSession
    {
        if (! is_string($publicId) || ! Str::isUuid($publicId) || (! is_string($userId) && ! is_int($userId))) {
            return null;
        }

        return BrowserSession::query()->usable()->where('user_id', $userId)->where('public_id', $publicId)->first();
    }

    /** Drop expired, revoked and legacy cookies before the guard can restore a session. */
    private function resolveRememberCookie(Request $request, SessionGuard $guard, ?BrowserSession $browserSession): ?BrowserSession
    {
        $cookie = $request->cookie($guard->getRecallerName());

        if ($cookie === null) {
            return null;
        }

        $segments = is_string($cookie) ? explode('|', $cookie, 5) : [];
        $rememberedSession = count($segments) === 4 && ctype_digit($segments[0])
            ? ($browserSession ?? $this->resolveBrowserSession($segments[3], $segments[0]))
            : null;

        if ($rememberedSession === null || ! $rememberedSession->is_remembered
            || $rememberedSession->public_id !== $segments[3] || (string) $rememberedSession->user_id !== $segments[0]) {
            $this->forgetRememberCookie($request, $guard);

            return null;
        }

        return $rememberedSession;
    }

    private function forgetRememberCookie(Request $request, SessionGuard $guard): void
    {
        $name = $guard->getRecallerName();
        $request->cookies->remove($name);
        Cookie::queue(Cookie::forget($name));
    }
}
