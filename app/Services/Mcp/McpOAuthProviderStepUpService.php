<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\User;
use App\Services\BrowserSessionVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Qiick\Oidc\Services\MultiFactorClaimService;
use Qiick\Oidc\Services\SsoOnlyModeService;

/** Reauthenticates the same linked provider identity without replacing the browser session. */
final readonly class McpOAuthProviderStepUpService
{
    public const string SESSION_KEY = 'mcp-oauth.provider_confirmation';

    public function __construct(
        private AuthorizationCodeFlowService $flow,
        private BrowserSessionVerificationService $verification,
        private SsoOnlyModeService $ssoOnly,
    ) {}

    public function canConfirm(User $user): bool
    {
        return ($user->password === null || ! $this->ssoOnly->canUseLocalLogin($user))
            && $this->verification->canConfirmWithSso($user);
    }

    public function begin(Request $request, string $attempt, string $purpose, string $target): string
    {
        $startedAt = Date::now()->unix();
        try {
            $redirect = $this->flow->redirect($request, ['prompt' => 'login', 'max_age' => '0'])->getTargetUrl();
        } catch (OidcException) {
            abort(422);
        }

        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $parameters);
        $request->session()->put(self::SESSION_KEY, [
            'state' => $parameters['state'] ?? null,
            'attempt' => $attempt,
            'purpose' => $purpose,
            'target' => $target,
            'startedAt' => $startedAt,
        ]);

        return $redirect;
    }

    public function authenticationTime(Request $request, User $user, int $startedAt): ?int
    {
        if (! $this->canConfirm($user)) {
            return null;
        }

        try {
            $identity = $this->flow->handleCallback($request);
        } catch (OidcException) {
            return null;
        }

        $assurance = new MultiFactorClaimService(
            ['mfa', 'hwk', 'swk', 'otp'],
            array_values(array_filter(config()->array('oidc.mfa.acr_values'), is_string(...))),
            config()->boolean('oidc.mfa.trust_provider'),
        );

        $authenticationTime = $identity->authTime();

        return $authenticationTime !== null && $authenticationTime >= $startedAt && $assurance->isSatisfied($identity)
            && $user->identities()->useWritePdo()->where('issuer', $identity->issuer)->where('subject', $identity->subject)->exists()
            ? min($authenticationTime, Date::now()->unix())
            : null;
    }
}
