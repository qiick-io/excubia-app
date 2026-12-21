<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Http\VaryHeaderMerger;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Qiick\HttpBasics\Locale\SetLocaleMiddleware;
use Symfony\Component\HttpFoundation\Response;

/** Negotiate before machine routing and cover probe responses without reading user settings. */
final class SetResponseLanguageMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $previousLocale = app()->getLocale();

        try {
            if (app(ApiRouteClassifier::class)->isApiRoute($request)) {
                $response = app(SetLocaleMiddleware::class)->handle($request, $next);
                VaryHeaderMerger::add($response->headers, 'Accept-Language');

                return $response;
            }

            $response = $next($request);

            if (! $response->headers->has('Content-Language')) {
                $response->headers->set('Content-Language', str_replace('_', '-', app()->getLocale()));
            }

            return $response;
        } finally {
            if (app()->getLocale() !== $previousLocale) {
                app()->setLocale($previousLocale);
            }
        }
    }
}
