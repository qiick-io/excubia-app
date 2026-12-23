<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\AiPricesSettingsController;
use App\Http\Controllers\Settings\AiSettingsController;
use App\Http\Controllers\Settings\AlertSubscriptionController;
use App\Http\Controllers\Settings\ApiKeyController;
use App\Http\Controllers\Settings\AppearanceSettingsController;
use App\Http\Controllers\Settings\AppearanceSidebarSettingsController;
use App\Http\Controllers\Settings\BrowserSessionController;
use App\Http\Controllers\Settings\ConnectedAppsController;
use App\Http\Controllers\Settings\DismissBrowserSessionTerminationOfferController;
use App\Http\Controllers\Settings\IdentityRecoveryController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\MailSettingsController;
use App\Http\Controllers\Settings\McpOAuthSettingsController;
use App\Http\Controllers\Settings\PasskeyRecoveryOptionsController;
use App\Http\Controllers\Settings\PerformanceSettingsController;
use App\Http\Controllers\Settings\PersonalDataExportController;
use App\Http\Controllers\Settings\PreviewApiKeyAccessController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ProjectIntegrationsSettingsController;
use App\Http\Controllers\Settings\ProjectLocalizationSettingsController;
use App\Http\Controllers\Settings\ProjectSecuritySettingsController;
use App\Http\Controllers\Settings\ProjectSettingsController;
use App\Http\Controllers\Settings\RevokeOtherBrowserSessionsController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\StepUpCallbackController;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Qiick\McpOAuth\McpOAuthAdminRoutes;

// Accessible from the password reset confirmation before the user signs in again.
Route::post('settings/security/revoke-other-browser-sessions', RevokeOtherBrowserSessionsController::class)
    ->middleware('throttle:6,1,browser-session-termination-offer')->name('security.revoke-other-browser-sessions');
Route::delete('settings/security/browser-session-termination-offer', DismissBrowserSessionTerminationOfferController::class)
    ->middleware('throttle:6,1,browser-session-termination-offer')->name('security.dismiss-browser-session-termination-offer');

// The passkeys package binds the bigint key on its own route.
app()->booted(static function (): void {
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->getByName('passkey.destroy')?->whereNumber('passkey');
});

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('user/identity-confirmation/finish', function () {
        $target = redirect()->intended(route('dashboard'))->getTargetUrl();
        // A file download needs a native navigation, which the profile page starts.
        $isExport = parse_url($target, PHP_URL_PATH) === route('profile.export', absolute: false);
        $response = $isExport ? to_route('profile.edit')->with('status', ProfileController::EXPORT_READY) : redirect($target);
        // Inertia visits are not tracked, so a later back() without a Referer would return to the confirmation page.
        session()->setPreviousUrl($response->getTargetUrl());

        return $response;
    })->name('identity-confirmation.finish');
    Route::get('settings/passkeys/recover', [IdentityRecoveryController::class, 'show'])
        ->name('identity-confirmation.recover-passkey');
    Route::get('settings/passkeys/recover/options', PasskeyRecoveryOptionsController::class)
        ->middleware('throttle:passkeys')->name('identity-confirmation.recovery-options');
    Route::prefix('settings/passkeys/recover')->name('identity-confirmation.')->middleware('throttle:10,1,factor-recovery')->group(function () {
        Route::post('totp', [IdentityRecoveryController::class, 'beginTotp'])->name('begin-recovered-totp');
        Route::post('totp/verify', [IdentityRecoveryController::class, 'completeTotp'])->name('complete-recovered-totp');
        Route::get('passkey', [IdentityRecoveryController::class, 'beginPasskey'])->name('begin-recovered-passkey');
        Route::post('passkey', [IdentityRecoveryController::class, 'completePasskey'])->name('complete-recovered-passkey');
    });
    Route::post('user/identity-confirmation/result', [StepUpCallbackController::class, 'result'])
        ->middleware('throttle:120,1,step-up-result')->name('identity-confirmation.result');
    Route::get('user/identity-confirmation/complete', fn () => response(__('Return to your original tab.'), headers: ['Cache-Control' => 'no-store']))
        ->name('identity-confirmation.complete');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('settings/locale', [LocaleController::class, 'update'])->name('locale.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The file holds everything Excubia knows about the person: password again, and few per hour.
    Route::get('settings/profile/export', PersonalDataExportController::class)
        ->middleware('throttle:5,60')
        ->name('profile.export');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    // Fleet label is Sessions; keep browser-sessions.* names and redirect the old path.
    Route::permanentRedirect('settings/browser-sessions', '/settings/sessions');
    Route::permanentRedirect('settings/browser-sessions/{path}', '/settings/sessions/{path}')
        ->where('path', '.*');
    Route::prefix('settings/sessions')->name('browser-sessions.')->group(function () {
        Route::get('/', [BrowserSessionController::class, 'index'])->name('index');
        Route::get('confirm', fn () => redirect()->route('browser-sessions.index'))
            ->name('confirm');
        Route::get('confirm-sso', fn (Request $request) => tap(
            to_route('password.confirm'),
            fn () => $request->session()->put('url.intended', route('browser-sessions.index', absolute: false)),
        ))->name('confirm-sso');
        Route::delete('{publicId?}', [BrowserSessionController::class, 'destroy'])->whereUuid('publicId')
            ->middleware('throttle:browser-session-revocation')->name('destroy');
    });

    Route::get('settings/connected-apps', [ConnectedAppsController::class, 'index'])
        ->name('connected-apps.index');
    Route::delete('settings/connected-apps/{grantId}', [ConnectedAppsController::class, 'destroy'])
        ->whereUuid('grantId')->name('connected-apps.destroy');
    McpOAuthAdminRoutes::registerGrantOversight('can:manage-mcp-oauth-grants');

    // Instance-wide integrations require authority over project settings.
    Route::middleware('can:update,'.Setting::class)->group(function () {
        Route::get('settings/project/integrations', [ProjectIntegrationsSettingsController::class, 'edit'])->name('project.integrations.edit');
        Route::put('settings/project/integrations/mcp-oauth', McpOAuthSettingsController::class)
            ->name('project.integrations.mcp-oauth.update');
        Route::put('settings/project/integrations/mcp-oauth/cimd', [McpOAuthSettingsController::class, 'updateCimd'])
            ->name('project.integrations.mcp-oauth.cimd.update');
        Route::put('settings/project/integrations', [ProjectIntegrationsSettingsController::class, 'update'])->name('project.integrations.update');
        Route::post('settings/project/integrations/test/{channel}', [ProjectIntegrationsSettingsController::class, 'sendTest'])
            ->whereIn('channel', ['webhook', 'slack', 'telegram'])
            ->middleware('throttle:10,1')
            ->name('project.integrations.test');
        Route::post('settings/project/integrations/webhook-secret', [ProjectIntegrationsSettingsController::class, 'issueWebhookSecret'])
            ->middleware('throttle:10,1')
            ->name('project.integrations.webhook-secret');
        Route::post('settings/project/integrations/webhook-enable', [ProjectIntegrationsSettingsController::class, 'enableWebhook'])
            ->name('project.integrations.webhook-enable');

    });

    Route::middleware('can:manageAlerts,'.Setting::class)->group(function () {
        // AI price table (#129), which the AI budgets and alerts use: a sub-page of Settings → AI (#331).
        Route::get('settings/ai/prices', [AiPricesSettingsController::class, 'edit'])->name('ai-prices.edit');
        Route::put('settings/ai/prices', [AiPricesSettingsController::class, 'update'])->name('ai-prices.update');
    });

    // The price table's address before #331, kept working for bookmarks and older links.
    Route::permanentRedirect('settings/ai-prices', '/settings/ai/prices');

    // Fleet AI map: Models (provider / prices) and Tools (toggles). Keep /settings/ai working.
    Route::permanentRedirect('settings/ai', '/settings/models');
    Route::get('settings/models', [AiSettingsController::class, 'edit'])
        ->middleware('can:viewAi,'.Setting::class)
        ->name('ai-settings.edit');
    Route::get('settings/tools', [AiSettingsController::class, 'editTools'])
        ->middleware('can:update,'.Setting::class)
        ->name('ai-tools.edit');

    // Personal API keys of the signed-in user (#315, #351): web session only, see ApiKeyPolicy.
    Route::middleware('auth:web')->group(function () {
        Route::get('settings/api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
        Route::get('settings/api-keys/effective-access', PreviewApiKeyAccessController::class)->name('api-keys.effective-access');
        Route::post('settings/api-keys', [ApiKeyController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('api-keys.store');
        Route::post('settings/api-keys/{apiKey}/rotate', [ApiKeyController::class, 'rotate'])
            ->whereUuid('apiKey')
            ->middleware('throttle:10,1')
            ->name('api-keys.rotate');
        Route::delete('settings/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])
            ->whereUuid('apiKey')
            ->name('api-keys.destroy');
    });

    // Alert emails of the signed-in user (#22): their own filters and a test mail to themselves.
    Route::put('settings/profile/alerts', [AlertSubscriptionController::class, 'update'])->name('profile.alerts.update');
    Route::post('settings/profile/alerts/test', [AlertSubscriptionController::class, 'sendTest'])
        ->middleware('throttle:10,1')
        ->name('profile.alerts.test');

    // Project settings, as in externa-core, behind `can-manage-project-settings` (SettingPolicy).
    Route::middleware('can:update,'.Setting::class)->group(function () {
        Route::get('settings/project', [ProjectSettingsController::class, 'edit'])->name('project.edit');
        Route::put('settings/project', [ProjectSettingsController::class, 'update'])->name('project.update');

        Route::get('settings/project/localization', [ProjectLocalizationSettingsController::class, 'edit'])->name('project.localization.edit');
        Route::put('settings/project/localization', [ProjectLocalizationSettingsController::class, 'update'])->name('project.localization.update');

        Route::get('settings/project/security', [ProjectSecuritySettingsController::class, 'edit'])->name('project.security.edit');
        Route::put('settings/project/security', [ProjectSecuritySettingsController::class, 'update'])->name('project.security.update');

        Route::get('settings/appearance', [AppearanceSettingsController::class, 'edit'])->name('appearance.edit');
        Route::put('settings/appearance', [AppearanceSettingsController::class, 'update'])->name('appearance.update');

        Route::get('settings/appearance/sidebar', [AppearanceSidebarSettingsController::class, 'edit'])->name('appearance.sidebar.edit');
        Route::put('settings/appearance/sidebar', [AppearanceSidebarSettingsController::class, 'update'])->name('appearance.sidebar.update');

        Route::put('settings/tools', [AiSettingsController::class, 'update'])->name('ai-tools.update');
        Route::put('settings/models', [AiSettingsController::class, 'updateModels'])->name('ai-settings.update');

        Route::get('settings/mail', [MailSettingsController::class, 'edit'])->name('mail-settings.edit');

        Route::get('settings/performance', [PerformanceSettingsController::class, 'edit'])->name('performance.edit');
        Route::put('settings/performance', [PerformanceSettingsController::class, 'update'])->name('performance.update');
        Route::post('settings/performance/flush-spatie-permissions', [PerformanceSettingsController::class, 'flushSpatiePermissions'])
            ->name('performance.flush-spatie-permissions');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
