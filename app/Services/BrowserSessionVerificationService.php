<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;

/** Shares Fortify's recent confirmation proof with the same-account SSO confirmation. */
class BrowserSessionVerificationService
{
    public const int CONFIRMATION_SECONDS = 300;

    public const string OIDC_STATE = 'browser_sessions.oidc_confirmation_state';

    public function __construct(private readonly ProviderConfigurationRepositoryContract $provider) {}

    public function isRecentlyConfirmed(Request $request): bool
    {
        $confirmedAt = $request->session()->get('auth.password_confirmed_at');
        $now = Date::now()->unix();

        return is_int($confirmedAt) && $confirmedAt <= $now && $now - $confirmedAt <= self::CONFIRMATION_SECONDS;
    }

    public function canConfirmWithSso(User $user): bool
    {
        return $this->provider->isEnabled()
            && $user->identities()->where('issuer', $this->provider->configuration()->issuer)->exists();
    }
}
