<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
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

    /**
     * The response to send instead of `$response`, which the exception handler has already rendered.
     *
     * An expired session (419), and a 500 or 503 of a form post or action, go back to the page the
     * user was on with a toast, so a reload never re-sends to an action URL. Guests get the page in
     * the auth layout: signed-in routes send them to the login before any 404, so the page reveals
     * nothing about what exists. If the page itself cannot be rendered (the database is down), the
     * framework's response stands, except for an Inertia request, which gets the page without
     * shared props.
     */
    public static function from(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        $isInertia = $request->headers->has('X-Inertia');

        if ($request->is('api/*') || $request->is('mcp') || $request->expectsJson()
            || $response->isRedirection() || $response->headers->has('X-Inertia')) {
            return $response;
        }

        $isPageStatus = in_array($status, [419, 429, ...self::STATUSES], true) || ($isInertia && $status >= 400);
        if (! $isPageStatus || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            if ($status === 429 && $request->routeIs('password.email') && $request->hasSession()) {
                // A throttled form (forgot password, #472) stays on its page with a toast.
                return self::backWithToast($request, __('Too many attempts. Please wait a minute and try again.'));
            }

            if ($status === 429 && ! $request->routeIs('profile.export') && ! $isInertia) {
                return $response;
            }

            if ($status === 419 || ($status >= 500 && ! $request->isMethod('GET') && $request->hasSession())) {
                return self::backWithToast($request, $status === 419
                    ? __('Your session expired. Please try again.')
                    : __('Something went wrong. Please try again.'));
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
            $page = Inertia::render('errors/error-page', [
                'status' => self::copyStatus($status, $request),
                'locale' => app()->getLocale(),
                'name' => config('app.name'),
            ])->toResponse($request)->setStatusCode($status);

            return self::keepHeaders($response, $page, $status);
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

    private static function errorPage(Response $response, Request $request, int $status): Response
    {
        $props = ['status' => self::copyStatus($status, $request)];

        if ($props['status'] === self::TOO_MANY_REQUESTS) {
            // Laravel's route throttle reports the remaining wait in seconds.
            $props['retryAfterSeconds'] = (int) $response->headers->get('Retry-After');
        }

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

        $page = Inertia::render('errors/error-page', $props)
            ->toResponse($request)
            ->setStatusCode($status);
        $page->headers->set('Vary', 'X-Inertia');

        // A full page render leaves the type to the server; with `nosniff` on every response
        // (qiick/laravel-http-basics) a browser would then show the HTML as text.
        if (! $page->headers->has('Content-Type')) {
            $page->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }

        return self::keepHeaders($response, $page, $status);
    }

    /** Keep the retry metadata from the route throttle and maintenance mode. */
    private static function keepHeaders(Response $response, Response $page, int $status): Response
    {
        $headers = $status === 429
            ? ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset']
            : ['Retry-After', 'Refresh'];

        foreach ($headers as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }

    /**
     * Back to the previous page of this app (never a foreign Referer), with an error toast.
     */
    private static function backWithToast(Request $request, string $message): RedirectResponse
    {
        $previousUrl = url()->previous();
        $isLocal = parse_url($previousUrl, PHP_URL_HOST) === $request->getHost();

        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return redirect()->to($isLocal ? $previousUrl : route('dashboard'));
    }
}
