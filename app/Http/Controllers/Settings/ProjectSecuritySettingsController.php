<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateProjectSecuritySettingsRequest;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Authentication & security project settings: password policy and breach check, login attempts, required 2FA
 * and SSO (OIDC). The client secret is write-only. The routes require `can-manage-project-settings`.
 */
class ProjectSecuritySettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(): Response
    {
        return Inertia::render('settings/authentication-security', [
            'settingsRevision' => $this->settings->revision(),
            'project' => [...$this->settings->forEditOnly([
                'breach_check',
                'login_max_attempts',
                'two_factor_required',
                'oidc_enabled',
                'oidc_issuer',
                'oidc_client_id',
                'has_oidc_client_secret',
                'oidc_button_label',
                'oidc_jit_provisioning',
                'oidc_auto_link',
                'oidc_only',
            ]),
                // The effective policy: a saved weak or medium one applies as strong.
                'password_policy' => $this->settings->passwordPolicy()->value,
            ],
            'passwordPolicies' => SettingsRepositoryService::PASSWORD_POLICIES,
            'oidcCallbackUrl' => route('oidc.callback'),
            'oidcBackchannelLogoutUrl' => route('oidc.backchannel-logout'),
        ]);
    }

    public function update(UpdateProjectSecuritySettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logProjectSettingsUpdate($request, 'security', $values);

        return to_route('project.security.edit');
    }
}
