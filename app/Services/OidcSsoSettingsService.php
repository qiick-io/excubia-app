<?php

declare(strict_types=1);

namespace App\Services;

use Qiick\Oidc\Contracts\SsoSettingsContract;

/**
 * The SSO switches of qiick/laravel-oidc, read from Settings → Application, where an
 * administrator changes them with an audited, permission-checked form.
 *
 * A settings store that cannot be read throws (the settings package does not swallow
 * database errors), as the contract requires: the package then keeps SSO-only mode
 * enforced and still delivers logouts.
 */
final readonly class OidcSsoSettingsService implements SsoSettingsContract
{
    public function __construct(private SettingsRepositoryService $settings) {}

    public function isEnabled(): bool
    {
        return $this->settings->isOidcEnabled();
    }

    public function isUserProvisioningEnabled(): bool
    {
        return $this->settings->isOidcJitProvisioningEnabled();
    }

    public function isAutoLinkEnabled(): bool
    {
        return $this->settings->isOidcAutoLinkEnabled();
    }

    public function isSsoOnlyEnabled(): bool
    {
        return $this->settings->isOidcOnlyEnabled();
    }

    /** Excubia offers no front-channel logout; back-channel logout ends sessions instead. */
    public function isFrontChannelLogoutEnabled(): bool
    {
        return false;
    }
}
