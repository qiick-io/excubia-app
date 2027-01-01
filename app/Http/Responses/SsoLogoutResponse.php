<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Providers\FortifyServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * After a logout from an SSO session, clears local history before sending the browser to the IdP
 * (OpenID Connect RP-Initiated Logout 1.0). Every other logout gets Fortify's own response.
 *
 * {@see FortifyServiceProvider} puts the URL on the request while the session still exists.
 */
final class SsoLogoutResponse implements LogoutResponse
{
    public const string END_SESSION_URL_ATTRIBUTE = 'oidc.end_session_url';

    public const string END_SESSION_URL_FLASH = 'oidcLogoutUrl';

    public function toResponse($request): Response
    {
        Inertia::clearHistory();
        $endSessionUrl = $request->attributes->get(self::END_SESSION_URL_ATTRIBUTE);

        if (! is_string($endSessionUrl) || $request->wantsJson()) {
            return (new FortifyLogoutResponse)->toResponse($request);
        }

        Inertia::flash(self::END_SESSION_URL_FLASH, $endSessionUrl);

        return to_route('oidc.continue-logout');
    }
}
