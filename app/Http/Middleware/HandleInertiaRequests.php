<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use App\Services\SettingsRepositoryService;
use App\Services\SidebarProjectsService;
use App\Services\SystemHealthService;
use App\Services\ThemePresetService;
use App\Services\UserNotificationsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Middleware;
use Qiick\Access\Passwords\PasswordPolicyService;

class HandleInertiaRequests extends Middleware
{
    /**
     * An open page reloads its live data this long after each background interval starts: the
     * projects' pushes take a few seconds, and the scheduled tasks are still running.
     */
    private const int RELOAD_OFFSET_SECONDS = 20;

    /**
     * No automatic reload later than offset + window (40 seconds): the scheduled tasks query the
     * database for at least the first 20 seconds, so with the shortest idle timeout of one minute
     * it is still awake.
     */
    private const int RELOAD_WINDOW_SECONDS = 20;

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        if ($user === null) {
            // A revoked session may already have been deleted from session storage.
            Inertia::clearHistory();
        }
        $settings = app(SettingsRepositoryService::class);

        return [
            ...parent::share($request),
            'name' => $settings->appName(),
            'appVersion' => SystemHealthService::appVersion(),
            'appBuild' => SystemHealthService::appBuild(),
            // Open pages reload their live data only while the scheduled tasks keep the database awake (#849).
            'backgroundInterval' => [
                'minutes' => config()->integer('excubia.background_interval_minutes', 15),
                'reloadOffsetSeconds' => self::RELOAD_OFFSET_SECONDS,
                'reloadWindowSeconds' => self::RELOAD_WINDOW_SECONDS,
                // The browser's clock may be off: it counts the window from this server time.
                'serverTime' => Date::now()->getTimestampMs(),
            ],
            'auth' => [
                'user' => $user,
                // Only hides UI: the server still checks every request.
                'permissions' => $user instanceof User ? app(EffectivePermissionResolverService::class)->permissionsFor($user) : [],
                'roleNames' => $user instanceof User ? app(EffectivePermissionResolverService::class)->roleNamesFor($user) : [],
                'isSuperAdmin' => $user instanceof User && app(EffectivePermissionResolverService::class)->isSuperAdmin($user),
            ],
            'locale' => app()->getLocale(),
            'availableLocales' => config('i18n.available_locales', ['en' => 'English']),
            'projectSettings' => $settings->shared(),
            'isAssistantEnabled' => $settings->isAiEnabled(),
            // The hint under every new-password field, in the current locale.
            'passwordGuidance' => fn (): string => app(PasswordPolicyService::class)->guidance($settings->passwordPolicy()),
            // The policy minimum behind that hint, for the strength meter's "meets the policy" line.
            'passwordMinLength' => fn (): int => $settings->passwordPolicy()->minLength(),
            // The saved theme, so the Appearance live preview can restore it when leaving the page.
            'projectAppearance' => function (): array {
                $theme = app(ThemePresetService::class)->current();

                return [
                    'themePreset' => $theme['themePreset'],
                    ...app(SettingsRepositoryService::class)->brandingUrls(),
                    'themeCss' => array_intersect_key($theme, array_flip(['light', 'dark', 'brandPrimary', 'brandPrimaryDark', 'brandPrimaryForeground', 'brandPrimaryDarkForeground'])),
                ];
            },
            // Pinned and needs-attention projects under "Projects" (#273), checked on this request.
            'sidebarProjects' => fn (): array => $user instanceof User
                ? app(SidebarProjectsService::class)->forUser($user)
                : ['pinned' => [], 'needsAttention' => []],
            // The bell's unread badge (#296): read on every visit, so it updates on navigation
            // without broadcasting.
            'notifications' => fn (): array => [
                'unread_count' => $user instanceof User ? app(UserNotificationsService::class)->unreadCount($user) : 0,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
