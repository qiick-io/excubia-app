<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\User;
use App\Services\SetupTokenService;
use Database\Seeders\PermissionSeeder;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Pest\Browser\Support\Selector;
use Qiick\Access\StepUp\StepUpService;

require_once __DIR__.'/BrowserSeedHelpers.php';
require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * Axe smoke for the main pages (#112), as in externa-core: fails on critical or serious
 * violations (`assertNoAccessibilityIssues(1)`) in light and dark, plus one high-contrast pass.
 * Runs in the `Accessibility` CI job, not in `php artisan test`.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('focuses and announces the first invalid AI price cell in form order', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visitA11y(route('ai-prices.edit', absolute: false), $mode)
        ->resize(390, 600)
        ->press('Add model')
        ->click('[data-test="ai-prices-save"]')
        ->assertPresent('input[aria-label^="Model of row"][aria-invalid="true"]:focus')
        ->assertScript(<<<'JS'
            () => {
                const control = document.activeElement;
                const error = document.getElementById(control.getAttribute('aria-describedby'));
                const announcement = document.getElementById('app-live-assertive');
                return Boolean(error?.textContent?.trim() && announcement?.textContent.includes(error.textContent.trim()));
            }
            JS)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('has no critical or serious axe issues on login in light, dark and high contrast', function () {
    foreach (['light', 'dark', 'high-contrast'] as $mode) {
        $page = visitA11y('/login', $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }
});

it('has no critical or serious axe issues on the first-run wizard in light, dark and high contrast', function () {
    // Admin step: a fresh install without users (#116), opened with the one-time setup link.
    $setupToken = app(SetupTokenService::class)->issue();

    foreach (['light', 'dark', 'high-contrast'] as $mode) {
        $page = visitA11y('/setup#token='.$setupToken, $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }

    // Once any user exists, /setup is the closed page — not the first-project wizard.
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/setup', $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }
});
it('has no critical or serious axe issues on the main authenticated pages in light and dark', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    $paths = [
        route('dashboard', absolute: false),
        route('projects.index', absolute: false),
        route('projects.show', $project, false),
        route('projects.view', [$project, 'findings'], false).'?finding='.rawurlencode('laravel-backups|s3|'),
        route('projects.view', [$project, 'history'], false),
        route('projects.view', [$project, 'plan'], false),
        route('projects.view', [$project, 'licenses'], false),
        route('projects.view', [$project, 'runtime'], false),
        route('projects.view', [$project, 'ai'], false),
        route('projects.view', [$project, 'exceptions'], false),
        route('projects.view', [$project, 'schedule'], false),
        route('projects.view', [$project, 'alerts'], false),
        // Fleet views (#19, #20, #23) over the seeded report.
        route('fleet.show', absolute: false),
        route('fleet.view', 'advisories', false),
        route('fleet.view', 'eol', false),
        route('project.integrations.edit', absolute: false),
        route('ai-prices.edit', absolute: false),
        route('profile.edit', absolute: false),
        route('appearance.edit', absolute: false),
        route('project.edit', absolute: false),
        route('system.index', absolute: false),
        // Admin lists on the registry DataTable (app-ui wave 2).
        route('users.index', absolute: false),
        route('project-groups.index', absolute: false),
        route('groups.index', absolute: false),
        route('roles.index', absolute: false),
        route('permissions.index', absolute: false),
        route('jobs.index', absolute: false),
        route('activity-logs.index', absolute: false),
    ];

    foreach ($paths as $path) {
        foreach (['light', 'dark'] as $mode) {
            $page = visitA11y($path, $mode)
                ->assertPresent('#main-content')
                ->assertNoAccessibilityIssues(1);

            assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
        }
    }
});

it('names the overflowing Licenses content and lets the keyboard scroll it', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $region = Selector::getByRoleSelector('region', ['name' => 'Scrollable content', 'exact' => true]);
    $page = visitA11y(route('projects.view', [$project, 'licenses'], false), $mode)
        ->resize(1024, 480)
        ->assertVisible($region)
        ->assertNoAccessibilityIssues(1);
    assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();

    // Start at main and follow the real tab order through the project controls.
    $hasRegionFocus = "() => document.activeElement.matches('[data-slot=page-layout-scroll]')";
    $page->keys('#main-content', 'Tab');

    for ($tab = 0; $tab < 20 && ! $page->script($hasRegionFocus); $tab++) {
        $page->keys(':focus', 'Tab');
    }

    $page->assertScript($hasRegionFocus, true)
        ->keys(':focus', 'PageDown')
        ->assertScript(<<<'JS'
            async () => {
                const deadline = performance.now() + 1000;
                while (document.activeElement.scrollTop === 0 && performance.now() < deadline) {
                    await new Promise(requestAnimationFrame);
                }
                return document.activeElement.scrollTop > 0;
            }
            JS);
})->with(['light', 'dark']);

it('shows a throttled personal data export with retry guidance and a way back', function (string $mode) {
    $this->freezeTime();
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::Reader->value));
    identityProof($this, 'recent');
    $exportUrl = route('profile.export');

    foreach (range(1, 5) as $attempt) {
        $this->get($exportUrl)->assertOk();
    }

    $this->travel(22)->minutes();

    visitA11y(route('profile.export', absolute: false), $mode)
        ->assertPresent('#main-content')
        ->assertSee('Personal data export limit reached')
        ->assertSee('Try downloading your personal data again in about 38 minutes.')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors()
        ->click('Back to profile settings')
        ->assertPathIs(route('profile.edit', absolute: false));
})->with(['light', 'dark']);

it('exposes exact names for both project colour text fields and lets the keyboard edit them', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $light = Selector::getByRoleSelector('textbox', ['name' => 'Project color', 'exact' => true]);
    $dark = Selector::getByRoleSelector('textbox', ['name' => 'Project color (dark)', 'exact' => true]);
    $page = visitA11y(route('appearance.edit', absolute: false), $mode)
        ->assertVisible($light)
        ->assertVisible($dark)
        ->assertNoAccessibilityIssues(1);
    assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();

    $page->keys('#project_color', 'Tab')
        ->assertScript("() => document.activeElement.matches('input[name=project_color]')", true)
        ->keys($light, ['Shift+Digit3', '1', '2', '3', '4', '5', '6'])
        ->assertValue($light, '#123456')
        ->keys('#project_color_dark', 'Tab')
        ->assertScript("() => document.activeElement.matches('input[name=project_color_dark]')", true);
})->with(['light', 'dark']);

it('restores keyboard focus after closing named shell overlays', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    seededA11yProject();
    $page = visitA11y(route('dashboard', absolute: false), $mode);
    $overlays = [
        ['[data-slot=sidebar-trigger]', 'Shift+Slash', 'Keyboard shortcuts', 'button', 'Close'],
        ['button[aria-label="Search"]', 'Enter', 'Command palette', 'combobox', 'Search or jump to…'],
        ['[data-test=notifications-bell]', 'Enter', 'Notifications', 'button', 'Close'],
    ];

    foreach ($overlays as [$opener, $key, $dialogName, $controlRole, $controlName]) {
        $dialog = Selector::getByRoleSelector('dialog', ['name' => $dialogName, 'exact' => true]);
        $control = Selector::getByRoleSelector($controlRole, ['name' => $controlName, 'exact' => true]);
        $page->keys($opener, $key)
            ->assertVisible($dialog)
            ->assertVisible($dialog.' >> '.$control)
            ->assertScript("() => document.activeElement.closest('[role=dialog]') !== null", true)
            ->keys(':focus', 'Tab')
            ->assertScript("() => document.activeElement.closest('[role=dialog]') !== null", true);
        assertA11yOverlay($page);

        $page->keys(':focus', 'Escape')
            ->wait(0.5)
            ->assertNotPresent('[role=dialog]')
            ->assertScript('() => document.activeElement.matches('.json_encode($opener, JSON_THROW_ON_ERROR).')', true);
    }

    $page->keys('#main-content', 'ControlOrMeta+k')
        ->assertVisible(Selector::getByRoleSelector('dialog', ['name' => 'Command palette', 'exact' => true]))
        ->keys(':focus', 'Escape')
        ->wait(0.5)
        ->assertScript("() => document.activeElement.matches('#main-content')", true);
})->with(['light', 'dark']);

it('restores focus after cancelling project confirmation and after closing a new push token', function (string $mode) {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = Project::factory()->create(['name' => 'Shop']);
    $actions = Selector::getByRoleSelector('button', ['name' => 'Actions for Shop', 'exact' => true]);
    $newToken = Selector::getByRoleSelector('menuitem', ['name' => 'New push token', 'exact' => true]);
    $confirm = Selector::getByRoleSelector('alertdialog', ['name' => 'New push token for “Shop”?', 'exact' => true]);
    $token = Selector::getByRoleSelector('dialog', ['name' => 'Push token for “Shop”', 'exact' => true]);
    $page = visitA11y(route('projects.index', absolute: false), $mode)
        ->keys($actions, 'Enter')
        ->keys($newToken, 'Enter')
        ->assertVisible($confirm)
        ->assertScript("() => document.activeElement.textContent.trim() === 'Cancel'", true);
    assertA11yOverlay($page);

    $page->keys(':focus', 'Escape')
        ->wait(0.5)
        ->assertNotPresent('[role=alertdialog]')
        ->assertScript("() => document.activeElement.getAttribute('aria-label') === 'Actions for Shop'", true);
    expect($project->fresh()->push_token_hash)->toBeNull();

    $page->keys($actions, 'Enter')
        ->keys($newToken, 'Enter')
        ->keys(Selector::getByRoleSelector('button', ['name' => 'Issue new token', 'exact' => true]), 'Enter');
    confirmBrowserIdentity($page)
        ->waitForText('Push token for “Shop”')
        ->assertVisible($token);
    assertA11yOverlay($page);

    $page->keys(':focus', 'Escape')
        ->wait(0.5)
        ->assertNotPresent('[role=dialog]')
        ->assertScript("() => document.activeElement.matches('#main-content')", true);
})->with(['light', 'dark']);

it('restores focus to two-factor setup after closing its dialog', function (string $mode) {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $page = visitA11y(route('security.edit', absolute: false), $mode);
    confirmBrowserIdentity($page, isDialog: false)
        ->assertPathIs(route('security.edit', absolute: false))
        ->keys(Selector::getByRoleSelector('button', ['name' => 'Enable 2FA', 'exact' => true]), 'Enter');
    confirmBrowserTwoFactorSetup($page)
        ->assertVisible(Selector::getByRoleSelector('dialog', ['name' => 'Enable two-factor authentication', 'exact' => true]))
        ->assertVisible(Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]))
        ->assertVisible(Selector::getByRoleSelector('button', ['name' => 'Copy the secret', 'exact' => true]));
    assertA11yOverlay($page);

    $page->keys(Selector::getByRoleSelector('button', ['name' => 'Continue', 'exact' => true]), 'Enter')
        ->assertVisible(Selector::getByRoleSelector('dialog', ['name' => 'Verify authentication code', 'exact' => true]))
        ->assertVisible(Selector::getByRoleSelector('textbox', ['name' => 'Authentication code', 'exact' => true]));
    assertA11yOverlay($page);

    $page->keys(':focus', 'Escape')
        ->assertNotPresent('[role=dialog]')
        ->assertVisible('#two-factor-setup-trigger:focus');
})->with(['light', 'dark']);

it('starts two-factor enrollment again when another tab cleared it', function (): void {
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    signInForConfirmation($this, $user);
    $setupTrigger = '#two-factor-setup-trigger';
    $setupKey = Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]);

    $page = visitA11y(route('security.edit', absolute: false), 'light');
    confirmBrowserIdentity($page, isDialog: false)->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertVisible($setupKey);
    $originalSecret = $user->refresh()->two_factor_secret;

    $page->keys(':focus', 'Escape')
        ->assertNotPresent('[role=dialog]')
        ->assertVisible($setupTrigger.':focus')
        ->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertValue($setupKey, Fortify::currentEncrypter()->decrypt($originalSecret))
        ->keys(':focus', 'Escape')
        ->assertNotPresent('[role=dialog]');

    // This is the action Fortify runs when another Security visit clears setup.
    app(DisableTwoFactorAuthentication::class)($user->refresh());
    // The browser test compresses three enrollment attempts into one minute.
    $this->travel(61)->seconds();

    $page->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertVisible($setupKey);
    $newSecret = $user->refresh()->two_factor_secret;
    expect($newSecret)->not->toBeNull()->not->toBe($originalSecret);
    $page->assertValue($setupKey, Fortify::currentEncrypter()->decrypt($newSecret));
});

it('prepares only one complete two-factor setup and discards late data after cancel', function (): void {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $setupTrigger = '#two-factor-setup-trigger';
    $setupKey = Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]);
    $page = visitA11y(route('security.edit', absolute: false), 'light');
    confirmBrowserIdentity($page, isDialog: false)->assertVisible($setupTrigger);

    $page->script(<<<'JS'
        () => {
            const fetchFromServer = window.fetch.bind(window);
            window.setupKeyRequests = 0;
            window.enableRequests = 0;
            document.addEventListener('inertia:start', ({ detail: { visit } }) => {
                if (visit.url.pathname === '/user/two-factor-authentication' && visit.method === 'post') {
                    window.enableRequests += 1;
                }
            });
            window.fetch = (input, options) => {
                if (new URL(input.url ?? input, location.href).pathname !== '/user/two-factor-secret-key') {
                    return fetchFromServer(input, options);
                }

                if (window.setupKeyRequests === 0) {
                    window.setupKeyRequests += 1;
                    // A key replaced after the QR request must never be shown with that QR.
                    return Promise.resolve(Response.json({ secretKey: 'replacement-setup-key' }));
                }

                const response = fetchFromServer(input, options);
                if (!new Headers(options.headers).has('X-Identity-Confirmation')) {
                    return response;
                }

                window.setupKeyRequests += 1;
                if (window.setupKeyRequests === 2) {
                    const lateResponse = response.then(async (receivedResponse) => {
                        // Buffer the body too, so no network work remains after release.
                        const payload = await receivedResponse.json();
                        receivedResponse.json = () => Promise.resolve(payload);
                        const release = Promise.withResolvers();
                        window.heldSetupSignal = options.signal;
                        window.releaseSetupKey = async () => {
                            release.resolve();
                            return (await lateResponse).status;
                        };
                        await release.promise;
                        return receivedResponse;
                    });
                    return lateResponse;
                }

                return response;
            };
        }
        JS);

    $page->keys($setupTrigger, 'Enter');
    confirmBrowserIdentity($page);
    confirmBrowserIdentity($page);
    $page->assertSee('Could not load two-factor setup. Choose Enable 2FA to try again.')
        ->assertNotPresent('[role=dialog]')
        ->assertScript('() => window.setupKeyRequests === 1')
        ->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertScript('() => typeof window.releaseSetupKey === "function"')
        ->assertVisible($setupTrigger.'[aria-busy="true"]')
        ->assertScript("() => Number(getComputedStyle(document.querySelector('{$setupTrigger}')).opacity) < 1")
        ->assertNotPresent('[role=dialog]')
        ->keys($setupTrigger, 'Enter')
        ->keys(Selector::getByRoleSelector('button', ['name' => 'Cancel', 'exact' => true]), 'Enter')
        ->assertVisible($setupTrigger.':focus[aria-busy="false"]')
        ->assertScript('() => window.setupKeyRequests === 2 && window.enableRequests === 2 && window.heldSetupSignal.aborted');

    $this->travel(61)->seconds();
    $page->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertVisible($setupKey)
        ->keys(':focus', 'Escape')
        ->assertNotPresent('[role=dialog]');
    expect($page->script('() => window.releaseSetupKey()'))->toBe(200);
    $page->assertNotPresent('[role=dialog]')
        ->assertScript('() => window.setupKeyRequests === 3');
});

it('asks for confirmation again when the two-factor setup proof expires before the QR read', function (): void {
    $this->freezeTime();
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $securityPath = route('security.edit', absolute: false);
    $setupTrigger = '#two-factor-setup-trigger';
    $page = visitA11y($securityPath, 'light');
    confirmBrowserIdentity($page, isDialog: false)->assertVisible($setupTrigger);

    $page->script(<<<'JS'
        () => {
            const fetchFromServer = window.fetch.bind(window);
            window.fetch = (input, options) => {
                if (new URL(input.url ?? input, location.href).pathname === '/user/two-factor-qr-code'
                    && new Headers(options.headers).has('X-Identity-Confirmation')) {
                    window.fetch = fetchFromServer;
                    return new Promise((resolve) => {
                        window.requestSetupQr = async () => {
                            const response = await fetchFromServer(input, options);
                            resolve(response);
                            return response.status;
                        };
                    });
                }

                return fetchFromServer(input, options);
            };
        }
        JS);

    $page->keys($setupTrigger, 'Enter');
    confirmBrowserIdentity($page);
    confirmBrowserIdentity($page);
    $page->assertScript('() => typeof window.requestSetupQr === "function"');
    $this->travel(StepUpService::FRESHNESS + 1)->seconds();
    expect($page->script('() => window.requestSetupQr()'))->toBe(423);
    $page->assertSee('Your confirmation expired. Confirm again to continue.');
    confirmBrowserIdentity($page);
    confirmBrowserIdentity($page)
        ->assertPathIs($securityPath)
        ->assertVisible(Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]));
});

/** Evaluates contrast at the overlay's settled opacity instead of mid-transition. */
function assertA11yOverlay(mixed $page): void
{
    $page->script(<<<'JS'
        async () => {
            await new Promise(requestAnimationFrame);
            const overlays = document.querySelectorAll(
                '[role=dialog], [role=alertdialog], [data-slot$="-overlay"]',
            );
            await Promise.allSettled(Array.from(overlays).flatMap(
                (overlay) => overlay.getAnimations().map((animation) => animation.finished),
            ));
        }
        JS);

    assertAxeCheckedColorContrast($page->assertNoAccessibilityIssues(1))->assertNoJavaScriptErrors();
}

it('has no critical or serious axe issues on the dashboard in high contrast', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    seededA11yProject();

    $page = visitA11y(route('dashboard', absolute: false), 'high-contrast')
        ->assertPresent('#main-content')
        ->assertNoAccessibilityIssues(1);

    assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
});

it('exposes a primary heading and unique dashboard landmarks in every theme', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();
    $paths = [route('dashboard', absolute: false), route('projects.show', $project, false), route('profile.edit', absolute: false)];

    foreach ($paths as $path) {
        $page = visitA11y($path, $mode)->assertPresent('#main-content h1')->assertNoAccessibilityIssues(1);
        expect($page->script("() => document.querySelectorAll('#main-content h1').length"))->toBe(1);

        if ($path === route('dashboard', absolute: false)) {
            $regions = $page->script(<<<'JS'
                async () => {
                    const tables = Array.from(document.querySelectorAll('[data-slot="card-table-scroll"]'));
                    for (const table of tables) {
                        table.style.maxHeight = '30px';
                    }
                    await new Promise(requestAnimationFrame);
                    await new Promise(requestAnimationFrame);
                    return Array.from(document.querySelectorAll('[data-slot="card-table-scroll"][role="region"]'))
                        .map((table) => table.getAttribute('aria-label'));
                }
                JS);
            expect(count($regions))->toBeGreaterThanOrEqual(2)
                ->and(array_unique($regions))->toBe($regions);
        }

        $issues = $page->script(<<<'JS'
            async () => (await window.axe.run({ runOnly: ['page-has-heading-one', 'landmark-unique'] }))
                .violations.map((result) => result.id)
            JS);
        expect($issues)->toBe([]);
    }
})->with(['light', 'dark', 'high-contrast']);

it('has no critical or serious axe issues on the error pages in light and dark', function () {
    foreach (['light', 'dark'] as $mode) {
        // Guest on an unknown URL: the auth layout (#423).
        $page = visitA11y('/no-such-page', $mode)
            ->assertSee('Page not found')
            ->assertSee('Sign in')
            ->assertNoAccessibilityIssues(1);
        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));

    foreach (['light', 'dark'] as $mode) {
        foreach (['/projects/no-such-project' => 'Page not found', '/users' => 'Access denied'] as $path => $title) {
            $page = visitA11y($path, $mode)
                ->assertSee($title)
                ->assertSee('Back to dashboard')
                ->assertNoAccessibilityIssues(1);
            assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
        }
    }
});

it('makes the AI client setting and URL accessible by keyboard', function (string $mode): void {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $switch = Selector::getByRoleSelector('switch', ['name' => 'Allow AI clients to connect with OAuth', 'exact' => true]);
    $url = Selector::getByRoleSelector('textbox', ['name' => 'MCP URL', 'exact' => true]);
    $copy = Selector::getByRoleSelector('button', ['name' => 'Copy MCP URL', 'exact' => true]);

    visitA11y(route('project.integrations.edit', absolute: false), $mode)
        ->assertAttribute($switch, 'aria-checked', 'true')
        ->keys($switch, 'Space')
        ->assertAttribute($switch, 'aria-checked', 'false')
        ->assertVisible($url)
        ->assertVisible($copy)
        ->assertSee('Claude.ai')
        ->assertSee('ChatGPT')
        ->assertSee('Claude Code')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
