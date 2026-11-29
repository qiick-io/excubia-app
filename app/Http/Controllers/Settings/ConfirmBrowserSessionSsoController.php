<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\BrowserSessionVerificationService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;

/** Starts fresh authentication at the configured IdP without ending the current browser session. */
class ConfirmBrowserSessionSsoController extends Controller
{
    public function __invoke(Request $request, #[CurrentUser] User $user, BrowserSessionVerificationService $verification, AuthorizationCodeFlowService $flow): RedirectResponse
    {
        abort_unless($verification->canConfirmWithSso($user), 403);

        try {
            $response = $flow->redirect($request, ['prompt' => 'login', 'max_age' => '0']);
        } catch (OidcException) {
            return redirect()->route('browser-sessions.index')->withErrors(['sso' => __('Could not confirm your sign-in. Try again.')]);
        }

        parse_str((string) parse_url($response->getTargetUrl(), PHP_URL_QUERY), $parameters);
        $request->session()->put(BrowserSessionVerificationService::OIDC_STATE, $parameters['state'] ?? null);

        return $response;
    }
}
