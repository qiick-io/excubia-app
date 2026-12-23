<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Providers\FortifyServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * After a logout from an SSO session, sends the browser to the IdP to end its session too
 * (OpenID Connect RP-Initiated Logout 1.0). Every other logout gets Fortify's own response.
 *
 * {@see FortifyServiceProvider} puts the URL on the request while the session still exists.
 */
final class SsoLogoutResponse implements LogoutResponse
{
    public const string END_SESSION_URL_ATTRIBUTE = 'oidc.end_session_url';

    public function toResponse($request): Response
    {
        $endSessionUrl = $request->attributes->get(self::END_SESSION_URL_ATTRIBUTE);

        if (! is_string($endSessionUrl) || $request->wantsJson()) {
            return (new FortifyLogoutResponse)->toResponse($request);
        }

        // An Inertia visit cannot follow a redirect to another origin: this makes it a full page visit.
        return Inertia::location($endSessionUrl);
    }
}
