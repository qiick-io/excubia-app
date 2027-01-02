<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\SessionKey;
use Qiick\HttpBasics\Contracts\SupportedLocalesContract;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Replaces Laravel's default error pages with the qiick error page (app-ui `docs/error-pages.md`,
 * #423): 403, 404, 500, 503 and a throttled personal data export render `errors/error-page` in
 * the app shell (or the auth layout for guests). JSON, API and MCP requests keep Laravel's JSON
 * errors; a 500 with debug mode on keeps the framework's debug page.
 *
 * An Inertia request gets the page for every other error status too, because Inertia shows any
 * response that is not an Inertia page in a modal filled with the raw HTML.
 */
final class ErrorPageResponse
{
    private const array STATUSES = [403, 404, 500, 503];

    private const int TOO_MANY_REQUESTS = 429;

    private const int SESSION_EXPIRED = 419;

    /** Flash the page holds back for the next page: Inertia flash (a new API key, toasts) and legacy strings. */
    private const array HELD_BACK_FLASH = [SessionKey::FLASH_DATA, 'success', 'error', 'warning'];

    /**
     * The response to send instead of `$response`, which the exception handler has already rendered.
     *
     * An expired session (419) goes back to the page the user was on with a toast; a guest goes
     * straight to sign-in. A 500 or 503 of a full-page form post goes back with a toast, so a reload
     * never re-sends to an action URL; an Inertia request gets the page with its status instead.
     * Guests get the page in the auth layout: signed-in routes send them to the login before any 404,
     * so the page reveals nothing about what exists. If the page itself cannot be rendered (the
     * database is down), the framework's response stands, except for an Inertia request, which gets
     * the page without shared props. The page never carries or uses up session flash.
     */
    public static function from(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        $isInertia = $request->headers->has('X-Inertia');

        // A redirect, an Inertia page or an exception-carried Inertia location (409) already works.
        if ($request->is('api', 'api/*', 'mcp') || $request->expectsJson()
            || $response->isRedirection() || $response->headers->has('X-Inertia') || $response->headers->has('X-Inertia-Location')) {
            return $response;
        }

        $isPageStatus = in_array($status, [self::SESSION_EXPIRED, self::TOO_MANY_REQUESTS, ...self::STATUSES], true) || ($isInertia && $status >= 400);
        if (! $isPageStatus || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            if ($status === self::TOO_MANY_REQUESTS && $request->routeIs('password.email') && $request->hasSession()) {
                // A throttled form (forgot password, #472) stays on its page with a toast.
                return self::backWithToast($request, __('Too many attempts. Please wait a minute and try again.'));
            }

            if ($status === self::TOO_MANY_REQUESTS && ! $request->routeIs('profile.export') && ! $isInertia) {
                return $response;
            }

            if ($status === self::SESSION_EXPIRED && $request->hasSession()) {
                return self::sessionExpired($request);
            }

            if ($status >= 500 && ! $isInertia && ! $request->isMethod('GET') && ! $request->isMethod('HEAD') && $request->hasSession()) {
                return self::backWithToast($request, __('Something went wrong. Please try again.'));
            }

            return self::errorPage($response, $request, $status);
        } catch (Throwable) {
            return $isInertia ? self::withoutSharedProps($response, $request, $status) : $response;
        }
    }

    /** The guest-layout page with no props that need the session user or the database. */
    private static function withoutSharedProps(Response $response, Request $request, int $status): Response
    {
        try {
            Inertia::flushShared();

            return self::keepHeaders($response, self::page($request, $status, [
                ...self::retryAfterProps($response, $request, $status),
                'locale' => app()->getLocale(),
                'name' => config('app.name'),
            ]), $status);
        } catch (Throwable) {
            return $response;
        }
    }

    /**
     * The status whose copy the page shows. The 429 copy is about the data export; another status
     * keeps its HTTP code and shows the nearest standard copy.
     */
    private static function copyStatus(int $status, Request $request): int
    {
        return match (true) {
            in_array($status, self::STATUSES, true) => $status,
            $status === self::TOO_MANY_REQUESTS && $request->routeIs('profile.export') => self::TOO_MANY_REQUESTS,
            $status === self::TOO_MANY_REQUESTS => 503,
            $status === Response::HTTP_UNAUTHORIZED => 403,
            $status >= 500 => 500,
            default => 404,
        };
    }

    /**
     * The remaining wait of a throttled data export, which its page shows.
     *
     * @return array<string, int>
     */
    private static function retryAfterProps(Response $response, Request $request, int $status): array
    {
        // Laravel's route throttle reports the remaining wait in seconds.
        return self::copyStatus($status, $request) === self::TOO_MANY_REQUESTS
            ? ['retryAfterSeconds' => (int) $response->headers->get('Retry-After')]
            : [];
    }

    private static function errorPage(Response $response, Request $request, int $status): Response
    {
        $props = self::retryAfterProps($response, $request, $status);

        // Route model binding fails before HandleInertiaRequests runs, so share its props here: the
        // app shell needs `auth`. A 5xx may come from the database those props read, so it renders
        // the guest layout, as does a request without a session (maintenance mode, an unmatched URL).
        if ($status < 500 && $request->hasSession()) {
            Inertia::share(app(HandleInertiaRequests::class)->share($request));
        } elseif (! $request->hasSession()) {
            // An unmatched URL bypasses web middleware. The locale cookie needs no session or database.
            $cookieLocale = $request->cookie('locale');
            $locale = is_string($cookieLocale) && in_array($cookieLocale, app(SupportedLocalesContract::class)->all(), true)
                ? $cookieLocale
                : app()->getLocale();
            app()->setLocale($locale);
            $props['locale'] = $locale;
        }

        return self::keepHeaders($response, self::page($request, $status, $props), $status);
    }

    /**
     * The error page without any session flash: it must not show or use up a message meant for the
     * next page, such as a new API key. The flash stays in the session for the page after the error.
     *
     * @param  array<string, mixed>  $props
     */
    private static function page(Request $request, int $status, array $props): Response
    {
        $session = $request->hasSession() ? $request->session() : null;
        $flash = $session?->get(SessionKey::FLASH_DATA);
        $session?->forget(SessionKey::FLASH_DATA);

        try {
            $page = Inertia::render('errors/error-page', [
                ...$props,
                'status' => self::copyStatus($status, $request),
                // A retry repeats the request as a GET, which only a page visit survives.
                'isRetryable' => $request->isMethod('GET') || $request->isMethod('HEAD'),
            ])->toResponse($request)->setStatusCode($status);
        } finally {
            if ($session !== null) {
                if ($flash !== null) {
                    $session->put(SessionKey::FLASH_DATA, $flash);
                }

                // Keep only what this page held back. Validation errors already went out in the props
                // and age out as usual.
                $session->keep(array_values(array_filter(self::HELD_BACK_FLASH, $session->has(...))));
            }
        }

        $page->headers->set('Vary', 'X-Inertia');

        // A full page render leaves the type to the server; with `nosniff` on every response
        // (qiick/laravel-http-basics) a browser would then show the HTML as text.
        if (! $page->headers->has('Content-Type')) {
            $page->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }

        return $page;
    }

    /** Keep the retry metadata from the route throttle and maintenance mode, and a 405's Allow. */
    private static function keepHeaders(Response $response, Response $page, int $status): Response
    {
        $headers = $status === self::TOO_MANY_REQUESTS
            ? ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset']
            : ['Retry-After', 'Refresh', 'Allow'];

        foreach ($headers as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }

    /** Back to the page on this site with a toast; a guest goes straight to sign-in. */
    private static function sessionExpired(Request $request): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => __('Your session expired. Please try again.')]);
        $destination = self::sameOriginPreviousUrl($request);
        if ($request->user() !== null) {
            return redirect()->to($destination, Response::HTTP_SEE_OTHER);
        }

        // A protected page would redirect again and drop the toast.
        if ($destination !== route('login')) {
            redirect()->setIntendedUrl($destination);
        }

        return redirect()->to(route('login'), Response::HTTP_SEE_OTHER);
    }

    /** Back to the previous page of this app (never a foreign Referer), with an error toast. */
    private static function backWithToast(Request $request, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return redirect()->to(self::sameOriginPreviousUrl($request), Response::HTTP_SEE_OTHER);
    }

    /** The page the person came from on this site (same scheme, host and port), else the dashboard or sign-in. */
    private static function sameOriginPreviousUrl(Request $request): string
    {
        $previous = url()->previous();
        $isSameOrigin = parse_url($previous, PHP_URL_SCHEME) === $request->getScheme()
            && parse_url($previous, PHP_URL_HOST) === $request->getHost()
            && (parse_url($previous, PHP_URL_PORT) ?? ($request->isSecure() ? 443 : 80)) === $request->getPort();

        return $isSameOrigin ? $previous : route($request->user() !== null ? 'dashboard' : 'login');
    }
}
