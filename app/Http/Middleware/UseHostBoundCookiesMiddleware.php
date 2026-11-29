<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** Uses host-bound wire names while preserving the framework's internal cookie names and encryption purposes. */
class UseHostBoundCookiesMiddleware
{
    private const string PREFIX = '__Host-';

    public static function prefix(): string
    {
        return Config::boolean('session.secure') ? self::PREFIX : '';
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::prefix() === '') {
            return $next($request);
        }

        $internalCookies = [];

        foreach ($request->cookies->all() as $name => $value) {
            if (str_starts_with($name, self::PREFIX)) {
                $internalCookies[substr($name, strlen(self::PREFIX))] = $value;
            }
        }

        $request->cookies->replace($internalCookies);

        // Passkeys still reads the old cookie name itself. Prefer the token its client
        // explicitly supplied from the host-bound cookie over any leftover legacy one.
        $hostXsrfToken = $request->headers->get('X-Host-XSRF-TOKEN');

        if ($hostXsrfToken !== null) {
            $request->headers->set('X-XSRF-TOKEN', $hostXsrfToken);
        }

        $response = $next($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            $response->headers->setCookie(new Cookie(
                name: self::PREFIX.$cookie->getName(),
                value: $cookie->getValue(),
                expire: $cookie->getExpiresTime(),
                path: '/',
                secure: true,
                httpOnly: $cookie->isHttpOnly(),
                raw: $cookie->isRaw(),
                sameSite: $cookie->getSameSite(),
                partitioned: $cookie->isPartitioned(),
            ));
        }

        return $response;
    }
}
