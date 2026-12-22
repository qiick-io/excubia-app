<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Enums\ThemePresetEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

/**
 * Project settings pages copied from externa-core (General, Localization, Authentication &
 * security, Appearance, Sidebar, Performance), all behind `can-manage-project-settings`.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

function projectSettingsManager(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
}

function generalSettingsPayload(array $overrides = []): array
{
    return [
        'app_name' => 'Acme Health',
        'description' => 'Health of the Acme apps.',
        'url' => 'https://acme.example.com',
        'report_issue_url' => 'https://example.com/issues/new',
        'report_bug_url' => 'https://example.com/bugs/new',
        'report_error_url' => 'https://example.com/errors/new',
        'reports_kept_per_project' => 10,
        'stale_after_hours' => 12,
        'pennant_stale_after_days' => 45,
        'runtime_retention_days' => 7,
        'exceptions_retention_days' => 30,
        'activity_keep_latest' => 500,
        'activity_retention_days' => 400,
        'activity_max_rows' => 20000,
        ...$overrides,
    ];
}

function securitySettingsPayload(array $overrides = []): array
{
    return [
        'password_policy' => 'strong',
        'breach_check' => '1',
        'login_max_attempts' => 3,
        'two_factor_required' => '0',
        'oidc_enabled' => '0',
        'oidc_jit_provisioning' => '0',
        ...$overrides,
    ];
}

dataset('project settings pages', [
    'general' => ['project.edit', 'settings/general'],
    'localization' => ['project.localization.edit', 'settings/localization'],
    'authentication & security' => ['project.security.edit', 'settings/authentication-security'],
    'appearance' => ['appearance.edit', 'settings/appearance'],
    'sidebar' => ['appearance.sidebar.edit', 'settings/sidebar'],
    'performance' => ['performance.edit', 'settings/performance'],
]);

dataset('project settings writes', [
    'general' => ['put', 'project.update'],
    'localization' => ['put', 'project.localization.update'],
    'authentication & security' => ['put', 'project.security.update'],
    'appearance' => ['put', 'appearance.update'],
    'sidebar' => ['put', 'appearance.sidebar.update'],
    'permission cache flush' => ['post', 'performance.flush-spatie-permissions'],
    'self-monitoring switch' => ['put', 'performance.update'],
    'assistant switch' => ['put', 'ai-settings.update'],
]);

it('shows every project settings page to can-manage-project-settings', function (string $route, string $component) {
    $this->actingAs(projectSettingsManager())->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with('project settings pages');

it('keeps every project settings page behind can-manage-project-settings', function (string $route, string $component, RoleEnum $role) {
    $this->actingAs(assignTestRole(User::factory()->create(), $role->value))
        ->get(route($route))
        ->assertForbidden();
})->with('project settings pages')->with([RoleEnum::Admin, RoleEnum::Reader]);

it('keeps every project settings write behind can-manage-project-settings', function (string $method, string $route, RoleEnum $role) {
    $this->actingAs(assignTestRole(User::factory()->create(), $role->value))
        ->{$method}(route($route), [...generalSettingsPayload(), ...securitySettingsPayload()])
        ->assertForbidden();
})->with('project settings writes')->with([RoleEnum::Admin, RoleEnum::Reader]);

it('sends guests to the login page', function (string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
})->with('project settings pages');

it('shows defaults from config until a value is saved', function () {
    config([
        'excubia.reports_kept_per_project' => 30,
        'excubia.stale_after_hours' => 36,
        'excubia.pennant_stale_after_days' => 30,
        'excubia.runtime_retention_days' => 14,
        'excubia.exceptions_retention_days' => 90,
    ]);
    $manager = projectSettingsManager();

    $this->actingAs($manager)->get(route('project.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.app_name', null)
            ->where('project.report_bug_url', null)
            ->where('project.description', null)
            ->where('project.report_issue_url', null)
            ->where('project.reports_kept_per_project', 30)
            ->where('project.stale_after_hours', 36)
            ->where('project.pennant_stale_after_days', 30)
            ->where('project.runtime_retention_days', 14)
            ->where('project.exceptions_retention_days', 90)
            ->where('project.activity_keep_latest', 10000)
            ->where('project.activity_retention_days', 365)
            ->where('project.activity_max_rows', null));

    $this->actingAs($manager)->get(route('project.security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.password_policy', 'strong')
            ->where('project.breach_check', false)
            ->where('project.login_max_attempts', 5)
            ->where('project.two_factor_required', false)
            ->where('project.oidc_enabled', false)
            ->where('project.has_oidc_client_secret', false)
            ->where('passwordPolicies', SettingsRepositoryService::PASSWORD_POLICIES));
});

it('renames the installation organisation without replacing it', function (): void {
    $manager = projectSettingsManager();
    $this->actingAs($manager)->put(route('project.update'), generalSettingsPayload(['organisation_name' => 'Renamed Studio']))
        ->assertRedirect(route('project.edit'));
    $this->actingAs($manager)->put(route('project.update'), generalSettingsPayload())
        ->assertRedirect(route('project.edit'));

    $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => 'Renamed Studio']);
    $this->actingAs($manager)->get(route('project.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('organisationName', 'Renamed Studio'));
});

it('saves the general settings and the app uses them', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.update'), generalSettingsPayload())
        ->assertRedirect(route('project.edit'))
        ->assertInertiaFlashMissing('toast');

    $settings = app(SettingsRepositoryService::class);

    expect($settings->appName())->toBe('Acme Health')
        ->and($settings->reportBugUrl())->toBe('https://example.com/bugs/new')
        ->and($settings->reportsKeptPerProject())->toBe(10)
        ->and($settings->staleAfterHours())->toBe(12)
        ->and($settings->pennantStaleAfterDays())->toBe(45)
        ->and($settings->runtimeRetentionDays())->toBe(7)
        ->and($settings->exceptionsRetentionDays())->toBe(30)
        ->and($settings->all())->toMatchArray([
            'description' => 'Health of the Acme apps.',
            'url' => 'https://acme.example.com',
            'report_issue_url' => 'https://example.com/issues/new',
            'report_error_url' => 'https://example.com/errors/new',
        ]);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('name', 'Acme Health')
        ->where('projectSettings.reportBugUrl', 'https://example.com/bugs/new'));
});

it('accepts the legacy name key as an alias of app_name on general settings', function () {
    $payload = generalSettingsPayload();
    unset($payload['app_name']);
    $payload['name'] = 'Legacy Name Alias';

    $this->actingAs(projectSettingsManager())
        ->put(route('project.update'), $payload)
        ->assertRedirect(route('project.edit'))
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->appName())->toBe('Legacy Name Alias')
        ->and(app(SettingsRepositoryService::class)->all())->not->toHaveKey('name');
});

it('keeps app_name when both app_name and name are sent', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.update'), generalSettingsPayload([
            'app_name' => 'Canonical App Name',
            'name' => 'Should Be Ignored',
        ]))
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->appName())->toBe('Canonical App Name');
});

it('shares no report bug URL until one is saved, so the settings nav uses the issue form', function () {
    $this->actingAs(projectSettingsManager())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('projectSettings.reportBugUrl', null));

    expect(base_path('.github/ISSUE_TEMPLATE/bug_report.yml'))->toBeFile();
});

it('validates the general settings', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.update'), generalSettingsPayload([
            'app_name' => str_repeat('a', 101),
            'description' => str_repeat('a', 1001),
            'url' => 'ftp://example.com',
            'report_bug_url' => 'not a url',
            'report_error_url' => 'not a url',
            'reports_kept_per_project' => 'many',
            'stale_after_hours' => 9999,
            'pennant_stale_after_days' => 0,
            'runtime_retention_days' => 0,
        ]))
        ->assertSessionHasErrors(['app_name', 'description', 'url', 'report_bug_url', 'report_error_url', 'reports_kept_per_project', 'stale_after_hours', 'pennant_stale_after_days', 'runtime_retention_days']);
});

it('saves the authentication and security settings and the app uses them', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.security.update'), securitySettingsPayload())
        ->assertRedirect(route('project.security.edit'))
        ->assertInertiaFlashMissing('toast');

    $settings = app(SettingsRepositoryService::class);

    expect($settings->passwordPolicy())->toBe(PasswordPolicyEnum::Strong)
        ->and($settings->isPasswordBreachCheckEnabled())->toBeTrue()
        ->and($settings->loginMaxAttempts())->toBe(3)
        ->and($settings->isTwoFactorRequired())->toBeFalse()
        ->and(Password::default()->appliedRules())->toMatchArray(['min' => 15, 'max' => 128, 'uncompromised' => true]);
});

it('shows and saves a legacy weak or medium policy as the strong one it applies as', function (string $policy) {
    $settings = app(SettingsRepositoryService::class);
    $settings->save(['password_policy' => $policy]);
    $manager = projectSettingsManager();

    $this->actingAs($manager)->get(route('project.security.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('project.password_policy', 'strong'));

    $this->put(route('project.security.update'), securitySettingsPayload(['password_policy' => $policy]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.security.edit'));

    expect($settings->all()['password_policy'])->toBe('strong');
})->with(['weak', 'medium']);

it('records each breach check change with its value and the administrator who made it', function () {
    $manager = projectSettingsManager();

    $this->actingAs($manager)->put(route('project.security.update'), securitySettingsPayload(['breach_check' => '1']))
        ->assertSessionHasNoErrors();
    $this->put(route('project.security.update'), securitySettingsPayload(['breach_check' => '0']))
        ->assertSessionHasNoErrors();

    $changes = Activity::query()->where('log_name', 'settings')->where('properties->setting->key', 'breach_check')
        ->orderBy('id')->get();

    expect($changes)->toHaveCount(2)
        ->and($changes->pluck('causer_id')->map(fn (mixed $id): string => (string) $id)->unique()->all())->toBe([(string) $manager->id])
        ->and($changes[0]->attribute_changes['attributes']['breach_check'])->toBeTrue()
        ->and($changes[1]->attribute_changes['old']['breach_check'])->toBeTrue()
        ->and($changes[1]->attribute_changes['attributes']['breach_check'])->toBeFalse();
});

it('validates the authentication and security settings', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.security.update'), securitySettingsPayload([
            'password_policy' => 'none',
            'breach_check' => 'maybe',
            'login_max_attempts' => 0,
            'two_factor_required' => 'maybe',
        ]))
        ->assertSessionHasErrors(['password_policy', 'breach_check', 'login_max_attempts', 'two_factor_required']);
});

it('keeps the stored client secret when the field is left empty', function () {
    $manager = projectSettingsManager();
    $sso = [
        'oidc_enabled' => '1',
        'oidc_issuer' => 'https://idp.example.com/realms/excubia',
        'oidc_client_id' => 'excubia-app',
    ];

    $this->actingAs($manager)
        ->put(route('project.security.update'), securitySettingsPayload([...$sso, 'oidc_client_secret' => 'first-secret']))
        ->assertSessionHasNoErrors();

    $this->actingAs($manager)
        ->put(route('project.security.update'), securitySettingsPayload([...$sso, 'oidc_client_secret' => '']))
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->oidcClientSecret())->toBe('first-secret')
        ->and(app(SettingsRepositoryService::class)->isOidcLoginAvailable())->toBeTrue();
});

it('uses the saved login attempts for the login rate limit', function () {
    app(SettingsRepositoryService::class)->setMany(['login_max_attempts' => 2]);
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 2);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

it('sends users without 2FA to their security page when 2FA is required', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.security.update'), securitySettingsPayload(['two_factor_required' => '1']))
        ->assertRedirect(route('project.security.edit'));

    expect(app(SettingsRepositoryService::class)->isTwoFactorRequired())->toBeTrue();

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertRedirect(route('security.edit'));

    $this->actingAs(User::factory()->withTwoFactor()->create())
        ->get(route('dashboard'))
        ->assertOk();
});

it('saves the default language and uses it after the user and cookie choice', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.localization.update'), ['default_language' => 'de'])
        ->assertRedirect(route('project.localization.edit'))
        ->assertInertiaFlashMissing('toast');

    auth()->logout();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));
    $this->withUnencryptedCookie('locale', 'it')->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'it'));

    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
});

it('validates the default language', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('project.localization.update'), ['default_language' => 'fr'])
        ->assertSessionHasErrors('default_language');
});

it('saves the default appearance and uses it when there is no appearance cookie', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.update'), ['default_appearance' => 'dark'])
        ->assertRedirect(route('appearance.edit'))
        ->assertInertiaFlashMissing('toast');

    expect(app(SettingsRepositoryService::class)->defaultAppearance())->toBe('dark');

    auth()->logout();

    $this->get(route('login'))->assertSee("const appearance = 'dark';", false);
    $this->withUnencryptedCookie('appearance', 'light')->get(route('login'))
        ->assertSee("const appearance = 'light';", false);
});

it('validates the default appearance', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.update'), ['default_appearance' => 'sepia'])
        ->assertSessionHasErrors('default_appearance');
});

it('shares the default sidebar modules with every page', function () {
    $this->actingAs(projectSettingsManager())->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('projectSettings.sidebarModules', [
            ['id' => 'dashboard', 'enabled' => true, 'locked' => true],
            ['id' => 'projects', 'enabled' => true, 'locked' => false],
            ['id' => 'project-groups', 'enabled' => true, 'locked' => false],
            ['id' => 'fleet', 'enabled' => true, 'locked' => false],
            ['id' => 'assistant', 'enabled' => true, 'locked' => false],
            ['id' => 'activity', 'enabled' => true, 'locked' => false],
            ['id' => 'users', 'enabled' => true, 'locked' => false],
            ['id' => 'groups', 'enabled' => true, 'locked' => false],
            ['id' => 'settings', 'enabled' => true, 'locked' => true],
        ]));
});

it('saves the sidebar order and visibility, keeping locked modules on', function () {
    $manager = projectSettingsManager();

    $this->actingAs($manager)
        ->put(route('appearance.sidebar.update'), ['sidebar_modules' => json_encode([
            ['id' => 'groups', 'enabled' => true, 'locked' => false],
            ['id' => 'settings', 'enabled' => false, 'locked' => false],
            ['id' => 'users', 'enabled' => false, 'locked' => false],
            ['id' => 'dashboard', 'enabled' => false, 'locked' => true],
        ])])
        ->assertRedirect(route('appearance.sidebar.edit'))
        ->assertInertiaFlashMissing('toast');

    $expected = [
        ['id' => 'groups', 'enabled' => true, 'locked' => false],
        ['id' => 'settings', 'enabled' => true, 'locked' => true],
        ['id' => 'users', 'enabled' => false, 'locked' => false],
        ['id' => 'dashboard', 'enabled' => true, 'locked' => true],
        ['id' => 'projects', 'enabled' => true, 'locked' => false],
        ['id' => 'project-groups', 'enabled' => true, 'locked' => false],
        ['id' => 'fleet', 'enabled' => true, 'locked' => false],
        ['id' => 'assistant', 'enabled' => true, 'locked' => false],
        ['id' => 'activity', 'enabled' => true, 'locked' => false],
    ];

    $this->actingAs($manager)->get(route('appearance.sidebar.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('project.sidebar_modules', $expected));

    $this->actingAs($manager)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('projectSettings.sidebarModules', $expected));
});

it('validates the sidebar modules', function (array $modules) {
    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.sidebar.update'), ['sidebar_modules' => json_encode($modules)])
        ->assertSessionHasErrors();
})->with([
    'unknown module' => [[['id' => 'chat', 'enabled' => true]]],
    'duplicate module' => [[['id' => 'users', 'enabled' => true], ['id' => 'users', 'enabled' => false]]],
    'missing enabled flag' => [[['id' => 'users']]],
    'empty list' => [[]],
]);

it('inserts modules missing from the stored order next to their default neighbour', function () {
    app(SettingsRepositoryService::class)->setMany(['sidebar_modules' => [
        ['id' => 'settings', 'enabled' => true],
        ['id' => 'users', 'enabled' => false],
        ['id' => 'removed-module', 'enabled' => true],
    ]]);

    expect(app(SettingsRepositoryService::class)->sidebarModules())->toBe([
        ['id' => 'dashboard', 'enabled' => true, 'locked' => true],
        ['id' => 'projects', 'enabled' => true, 'locked' => false],
        ['id' => 'project-groups', 'enabled' => true, 'locked' => false],
        ['id' => 'fleet', 'enabled' => true, 'locked' => false],
        ['id' => 'assistant', 'enabled' => true, 'locked' => false],
        ['id' => 'activity', 'enabled' => true, 'locked' => false],
        ['id' => 'settings', 'enabled' => true, 'locked' => true],
        ['id' => 'users', 'enabled' => false, 'locked' => false],
        ['id' => 'groups', 'enabled' => true, 'locked' => false],
    ]);
});

it('shows the runtime and bootstrap cache status', function () {
    config(['cache.default' => 'array', 'queue.default' => 'sync']);

    $this->actingAs(projectSettingsManager())->get(route('performance.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('status.cacheStore', 'array')
            ->where('status.queueConnection', 'sync')
            ->where('status.appEnv', 'testing')
            ->has('status.appDebug')
            ->has('bootstrap', 4));
});

it('flushes the permission cache', function () {
    $manager = projectSettingsManager();
    $cacheKey = (string) config('permission.cache.key');

    // Spatie's Gate hook no longer warms it (qiick/laravel-access resolves permissions): warm it here.
    app(PermissionRegistrar::class)->getPermissions();
    expect(Cache::has($cacheKey))->toBeTrue();

    $this->actingAs($manager)
        ->post(route('performance.flush-spatie-permissions'))
        ->assertRedirect(route('performance.edit'))
        ->assertInertiaFlash('toast.type', 'success');

    expect(Cache::has($cacheKey))->toBeFalse();
});

it('turns the assistant on in Settings → AI → Models, off by default, and records who did it', function () {
    $manager = projectSettingsManager();
    $settings = app(SettingsRepositoryService::class);

    expect($settings->isAiEnabled())->toBeFalse();
    $this->actingAs($manager)->get(route('ai-settings.edit'))->assertInertia(fn (Assert $page) => $page->where('isEnabled', false));
    $this->get(route('ai.index'))->assertNotFound();

    $this->put(route('ai-settings.update'), ['isEnabled' => true])
        ->assertRedirect(route('ai-settings.edit'))
        ->assertInertiaFlash('toast.type', 'success');

    $activity = Activity::query()->where('event', 'settings_updated')->latest('id')->firstOrFail();

    expect($settings->isAiEnabled())->toBeTrue()
        ->and($activity->causer?->is($manager))->toBeTrue()
        ->and($activity->properties->all())->toMatchArray(['section' => 'ai', 'keys' => ['ai_enabled']]);
    $this->get(route('ai.index'))->assertOk();
    $this->put(route('ai-settings.update'), [])->assertSessionHasErrors('isEnabled');
});

it('turns self-monitoring off on Settings → Performance, on by default, and restarts the queue workers', function () {
    $manager = projectSettingsManager();
    $settings = app(SettingsRepositoryService::class);

    expect($settings->isSelfMonitoringEnabled())->toBeTrue();
    $this->actingAs($manager)->get(route('performance.edit'))->assertInertia(fn (Assert $page) => $page->where('isSelfMonitoringEnabled', true));

    $this->put(route('performance.update'), ['isEnabled' => false])
        ->assertRedirect(route('performance.edit'))
        ->assertInertiaFlash('toast.type', 'success');

    $activity = Activity::query()->where('event', 'settings_updated')->latest('id')->firstOrFail();

    expect($settings->isSelfMonitoringEnabled())->toBeFalse()
        ->and(Cache::has('illuminate:queue:restart'))->toBeTrue()
        ->and($activity->causer?->is($manager))->toBeTrue()
        ->and($activity->properties->all())->toMatchArray(['section' => 'performance', 'keys' => ['self_monitoring']]);
});

it('offers the built-in theme presets on the appearance page', function () {
    $this->actingAs(projectSettingsManager())->get(route('appearance.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('appearance.theme_preset', 'genziana')
            ->where('appearance.project_color', null)
            ->where('appearance.brand_passes_aa', true)
            ->has('appearance.theme_presets', count(ThemePresetEnum::cases()))
            ->where('appearance.theme_presets.0.slug', 'genziana')
            ->where('appearance.theme_presets.0.name', 'settings.appearance.themePresetGenziana')
            ->where('appearance.theme_presets.0.light.primary', '#1375A7')
            ->where('appearance.theme_presets.0.dark.primary', '#2FA8EA')
            ->where('appearance.theme_presets.0.light.background', '#FFFFFF'));
});

it('saves the theme preset and brand colours', function () {
    $manager = projectSettingsManager();

    $this->actingAs($manager)
        ->put(route('appearance.update'), [
            'theme_preset' => 'indaco',
            'project_color' => '#123456',
            'project_color_dark' => '',
            'default_appearance' => 'system',
        ])
        ->assertRedirect(route('appearance.edit'))
        ->assertSessionHasNoErrors();

    $settings = app(SettingsRepositoryService::class);

    expect($settings->themePreset())->toBe('indaco')
        ->and($settings->projectColor())->toBe('#123456')
        ->and($settings->projectColorDark())->toBeNull();

    $this->actingAs($manager)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('projectAppearance.themePreset', 'indaco')
            ->where('projectAppearance.themeCss.brandPrimary', '#123456')
            ->where('projectAppearance.themeCss.brandPrimaryDark', '#123456'));
});

it('keeps the stored theme preset when the request omits it', function () {
    app(SettingsRepositoryService::class)->setMany(['theme_preset' => 'robbia']);

    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.update'), ['default_appearance' => 'light'])
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->themePreset())->toBe('robbia');
});

it('rejects an unknown theme preset and invalid brand colours', function () {
    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.update'), [
            'theme_preset' => 'neon',
            'project_color' => 'red',
            'project_color_dark' => '#12345',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasErrors(['theme_preset', 'project_color', 'project_color_dark']);

    expect(app(SettingsRepositoryService::class)->themePreset())->toBe('genziana');
});

it('merges the shared base with the preset brand colours', function () {
    $genziana = app(ThemePresetService::class)->resolve(null, null, null);
    $ametista = app(ThemePresetService::class)->resolve('ametista', null, null);

    expect($genziana['themePreset'])->toBe('genziana')
        ->and($genziana['light']['primary'])->toBe('#1375A7')
        ->and($genziana['light']['sidebar'])->toBe(config('theme-presets.base.light.sidebar'))
        ->and($genziana['dark']['background'])->toBe('#0E171E')
        ->and($genziana['light']['ai'])->toBe('#7F35BB')
        ->and($ametista['light']['ai'])->toBe(config('theme-presets.ai_override_light.ai'))
        ->and($ametista['dark']['ai'])->toBe(config('theme-presets.ai_override_dark.ai'));
});

it('offers only the generic presets next to Genziana, named by translation keys', function () {
    $catalog = app(ThemePresetService::class)->catalog();

    expect(array_column($catalog, 'slug'))->toBe(['genziana', 'indaco', 'ametista', 'robbia', 'ardesia']);

    foreach (['en', 'it', 'de'] as $locale) {
        $translations = json_decode((string) file_get_contents(resource_path("js/locales/{$locale}.json")), true);

        foreach ($catalog as $preset) {
            expect($preset['name'])->toStartWith('settings.appearance.themePreset')
                ->and(data_get($translations, $preset['name']))->toBeString()->not->toBeEmpty();
        }
    }
});

it('falls back to Genziana for a slug that is no longer offered', function () {
    app(SettingsRepositoryService::class)->setMany(['theme_preset' => 'teal']);

    expect(app(SettingsRepositoryService::class)->themePreset())->toBe('genziana');

    $this->actingAs(projectSettingsManager())
        ->put(route('appearance.update'), ['theme_preset' => 'blue', 'default_appearance' => 'system'])
        ->assertSessionHasErrors(['theme_preset']);
});

it('takes Genziana from the official Excubia tokens and keeps its AA pairs', function () {
    $genziana = app(ThemePresetService::class)->resolve('genziana', null, null);

    expect($genziana['light'])->toMatchArray([
        'primary' => '#1375A7',
        'sidebar-accent' => '#EFF8FF',
        'sidebar-accent-foreground' => '#0B5377',
    ])->and($genziana['dark'])->toMatchArray([
        'primary' => '#2FA8EA',
        'sidebar-accent' => '#072333',
        'sidebar-accent-foreground' => '#7BCAFC',
    ]);

    $asCustomBrand = app(ThemePresetService::class)->resolve('genziana', '#1375A7', '#2FA8EA');

    expect($asCustomBrand['brandPassesAa'])->toBeTrue()
        ->and($asCustomBrand['brandPrimaryForeground'])->toBe($genziana['light']['primary-foreground'])
        ->and($asCustomBrand['brandPrimaryDarkForeground'])->toBe($genziana['dark']['primary-foreground']);
});

it('renders the theme variables of a non-default preset in the HTML', function () {
    app(SettingsRepositoryService::class)->setMany(['theme_preset' => 'indaco']);
    $indaco = config('theme-presets.presets.indaco');

    $this->get(route('login'))
        ->assertSee('<style id="excubia-theme-css">', false)
        ->assertSee('--primary: '.$indaco['light']['primary'].';', false)
        ->assertSee('--primary: '.$indaco['dark']['primary'].';', false)
        ->assertDontSee('--brand-primary:', false);
});

it('renders the custom brand colour with an accessible foreground', function () {
    app(SettingsRepositoryService::class)->setMany(['theme_preset' => 'indaco', 'project_color' => '#FFEE00']);

    $this->get(route('login'))
        ->assertSee('--brand-primary: #FFEE00;', false)
        ->assertSee('--brand-primary-foreground: #0E171E;', false);
});

it('keeps a contrast-safe focus ring for a low-contrast brand colour', function () {
    // #0F172A is about 17:1 on white but about 1.1:1 on the dark background (externa-core#453).
    $themeCss = app(ThemePresetService::class)->resolve('genziana', '#0F172A', null);

    expect($themeCss['light']['ring'])->toBe('#0F172A')
        ->and($themeCss['light']['sidebar-ring'])->toBe('#0F172A')
        ->and($themeCss['dark']['ring'])->toBe('var(--color-teal-400)')
        ->and($themeCss['dark']['sidebar-ring'])->toBe('var(--color-teal-400)');

    $faint = app(ThemePresetService::class)->resolve('genziana', '#F5F5F5', '#38BDF8');

    expect($faint['light']['ring'])->toBe('var(--color-teal-600)')
        ->and($faint['dark']['ring'])->toBe('#38BDF8');
});
