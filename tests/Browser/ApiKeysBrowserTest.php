<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';
require_once __DIR__.'/BrowserIdentityConfirmation.php';

const PROJECT_PERMISSION_SELECT = '[data-test="api-key-create-dialog"] button[id$="-projects"]';
const REPORT_PERMISSION_SELECT = '[data-test="api-key-create-dialog"] button[id$="-reports"]';
const API_KEY_EXPIRY_INPUT = '#api-key-create-form input[required]:not(#api-key-create-form-name)';

/**
 * Settings → API keys (#315, #364), built from the app-ui api-key items: a user creates a key
 * with write access and the optional restrictions, sees it once in the strict secret dialog
 * (Done stays disabled until the acknowledgement is ticked), rotates it and revokes it, in light
 * and dark, with no serious axe issue. After acknowledge, history.state must not keep the secret
 * and Back must not reopen the dialog.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

/**
 * Assert history.state has no issuedApiKey flash and does not retain the full plaintext secret.
 * (The list's `key_prefix` may still appear; that is not the secret.)
 */
function historyStateHidesSecret(string $plainSecret): string
{
    $encodedSecret = json_encode($plainSecret, JSON_THROW_ON_ERROR);

    return <<<JS
        () => {
            const encoded = JSON.stringify(window.history.state ?? null);
            if (encoded.includes('"issuedApiKey"')) {
                return false;
            }
            if (encoded.includes({$encodedSecret})) {
                return false;
            }
            return true;
        }
    JS;
}

it('creates a key, shows it once, rotates and revokes it', function (string $scheme) {
    config(['excubia.mcp_enabled' => true]);
    // A super-admin alone can create keys (decision 2026-11-26).
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    signInForConfirmation($this, $user);
    $expiryDay = now()->addDays(30);
    $expiryText = $expiryDay->format('m/d/Y').' 14:30';
    $expiryInstant = $expiryDay->utc()->setTime(14, 30)->toIso8601ZuluString();

    $page = visitA11y(route('api-keys.index', absolute: false), $scheme)
        ->resize(1280, 720)
        ->assertSee('No API keys yet')
        ->assertSee('Manage your account and settings.')
        ->assertScript(
            "() => Array.from(document.querySelectorAll('nav[aria-label=Settings] a'), (link) => link.textContent.trim())",
            ['Profile', 'Security', 'Sessions', 'Connected apps', 'API keys', 'General', 'Localization', 'Authentication & Security', 'Mail', 'Appearance', 'Sidebar', 'Performance', 'Integrations', 'Roles', 'Permissions', 'Jobs', 'System', 'Models', 'Tools', 'Report a Bug'],
        )
        ->assertSeeIn('nav[aria-label=Settings] a[aria-current=page]', 'API keys')
        ->assertScript(<<<'JS'
            () => {
                const supportLink = document.querySelector('nav[aria-label=Settings] a[target="_blank"]');
                supportLink.focus();
                const navigationPane = supportLink.closest('aside');

                return navigationPane.scrollTop > 0
                    && supportLink.getBoundingClientRect().bottom <= navigationPane.getBoundingClientRect().bottom;
            }
            JS, true)
        ->click('[data-test="api-key-create-open"]')
        ->fill('#api-key-create-form-name', 'Claude Code')
        ->assertSee('Key details')
        ->assertSee('Permissions')
        ->assertSee('Set all to')
        ->assertSee('Expiry')
        ->assertSee('Restrictions')
        ->assertSeeIn(PROJECT_PERMISSION_SELECT, 'Read')
        ->waitForText('This key can list projects')
        ->keys(REPORT_PERMISSION_SELECT, 'w')
        ->assertSeeIn(REPORT_PERMISSION_SELECT, 'Write')
        ->waitForText('This key can list projects, read report history')
        ->fill(API_KEY_EXPIRY_INPUT, $expiryText)
        ->fill('#api-key-create-form-ip_allowlist', '203.0.113.4, 10.0.0.0/8')
        ->fill('#api-key-create-form-rate_limit_per_minute', '120')
        ->click('[data-test="api-key-create-submit"]');
    confirmBrowserIdentity($page)
        ->waitForText('Copy the key for “Claude Code”')
        ->wait(1)
        ->assertPresent('[data-test="api-key-secret-value"]')
        ->assertDisabled('[data-test="api-key-secret-done"]')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(1);

    $apiKey = ApiKey::query()->sole();
    $secret = $page->value('[data-test="api-key-secret-value"]');
    expect($secret)->toStartWith($apiKey->key_prefix)
        ->and($secret)->toMatch(EXCUBIA_TOKEN_PATTERN)
        ->and($apiKey->scopes)->toBe(['projects:read', 'reports:write'])
        ->and($apiKey->expires_at?->toIso8601ZuluString())->toBe($expiryInstant)
        ->and($apiKey->ip_allowlist)->toBe(['203.0.113.4', '10.0.0.0/8'])
        ->and($apiKey->rate_limit_per_minute)->toBe(120);

    $page->click('[data-test="api-key-secret-acknowledge"]')
        ->click('[data-test="api-key-secret-done"]')
        ->wait(1)
        ->assertMissing('[data-test="api-key-secret-dialog"]')
        ->assertSeeIn('tbody tr:first-child', 'Claude Code')
        ->assertSeeIn('tbody tr:first-child', 'projects: read')
        ->assertSeeIn('tbody tr:first-child', 'reports: write')
        ->assertSeeIn('tbody tr:first-child', 'Active')
        // #422: after the one-time secret dialog, focus goes back to a Create button.
        ->assertScript("() => document.activeElement?.textContent?.includes('Create API key')", true)
        ->assertScript(historyStateHidesSecret($secret), true);

    $panel = '[data-test="api-key-detail-drawer"]';
    $row = $page->page()->locator('tbody tr')->first();
    $row->getByText('Claude Code', true)->click();
    $detail = $page->page()->locator($panel);
    $detail->getByText('This key')->first()->waitFor();
    $detail->getByText('reports: write', true)->waitFor();
    $page->page()->locator(':focus')->press('Escape');
    $detail->waitFor(['state' => 'detached']);

    $page->resize(390, 844)
        ->assertScript(<<<'JS'
            () => {
                const table = document.querySelector('[data-test=settings-content] [data-slot=table-panel-scroll]');
                const name = table.querySelector('tbody [data-pinned=left]');
                const actions = table.querySelector('tbody [data-pinned=right]');
                table.scrollLeft = table.scrollWidth;
                const bounds = table.getBoundingClientRect();

                return table.scrollLeft > 0
                    && Math.abs(name.getBoundingClientRect().left - bounds.left) < 2
                    && Math.abs(actions.getBoundingClientRect().right - bounds.right) < 2
                    && document.documentElement.scrollWidth === innerWidth;
            }
            JS, true)
        ->resize(1280, 720)
        ->click('[data-test="api-key-rotate"]');
    confirmBrowserIdentity($page)
        ->waitForText('Copy the new secret for “Claude Code”')
        ->assertSee('The previous secret keeps working until')
        ->assertNoJavaScriptErrors();

    $rotatedSecret = $page->value('[data-test="api-key-secret-value"]');
    expect($rotatedSecret)->not->toBe($secret)
        ->and($apiKey->fresh()->previous_key_valid_until)->not->toBeNull();

    $page->click('[data-test="api-key-secret-acknowledge"]')
        ->click('[data-test="api-key-secret-done"]')
        ->wait(1)
        ->assertMissing('[data-test="api-key-secret-dialog"]')
        ->assertScript(historyStateHidesSecret($rotatedSecret), true)
        ->click('[data-test="api-key-revoke"]')
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($page)
        ->waitForText('API key revoked.')
        ->assertNoJavaScriptErrors();

    // Revoked keys are hidden by default (Active filter): filter to Trashed to see the key.
    visit(route('api-keys.index', ['trashed' => 'trashed'], false))
        ->assertSeeIn('tbody tr:first-child', 'Revoked')
        ->assertNoJavaScriptErrors();

    expect($apiKey->fresh()->revoked_at)->not->toBeNull();

    // A new visit never shows the key again.
    visit(route('api-keys.index', absolute: false))
        ->assertMissing('[data-test="api-key-secret-dialog"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('defaults the localized expiry to 90 days and requires it within the maximum', function () {
    $user = assignTestRole(User::factory()->create(['locale' => 'de']), RoleEnum::SuperAdmin->value);
    signInForConfirmation($this, $user);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->fill('#api-key-create-form-name', 'Required expiry');

    $defaultExpiry = $page->value(API_KEY_EXPIRY_INPUT);

    $page
        ->click('[aria-label="Datum für Läuft ab auswählen"]')
        ->press('Leeren')
        ->assertValue(API_KEY_EXPIRY_INPUT, '')
        ->click('[data-test="api-key-create-submit"]')
        ->assertSee('Gib einen Wert ein.')
        ->fill(API_KEY_EXPIRY_INPUT, '31.12.2099 02:00')
        ->click('[data-test="api-key-create-submit"]')
        ->assertScript("() => document.querySelector('".API_KEY_EXPIRY_INPUT."').validity.customError");

    expect(ApiKey::query()->count())->toBe(0);

    $page->fill(API_KEY_EXPIRY_INPUT, $defaultExpiry)
        ->click('[data-test="api-key-create-submit"]');
    confirmBrowserIdentity($page)->assertPresent('[data-test="api-key-secret-dialog"]');

    $expiresAt = ApiKey::query()->sole()->expires_at;
    expect($expiresAt)->not->toBeNull();
    expect(abs($expiresAt->getTimestamp() - now()->addDays(90)->getTimestamp()))->toBeLessThan(120);
});

it('explains why an account without can-use-ai cannot create a key', function (string $scheme) {
    $user = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $this->actingAs($user);

    visitA11y(route('api-keys.index', absolute: false), $scheme)
        ->assertSee('No API keys yet')
        ->assertSee('Creating an MCP API key requires the Can use AI permission.')
        ->assertDontSee('Create API key')
        ->assertMissing('[data-test="api-key-create-open"]')
        ->assertMissing('[data-test="api-key-create-dialog"]')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(1);
})->with(['light', 'dark']);

it('keeps revocation available after the owner loses the permission to issue keys', function () {
    $user = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $apiKey = ApiKey::factory()->create(['owner_id' => $user->id, 'name' => 'Existing integration']);
    signInForConfirmation($this, $user);

    $page = visit(route('api-keys.index', absolute: false))
        ->assertSee('Creating an MCP API key requires the Can use AI permission.')
        ->assertSee('Existing integration')
        ->assertMissing('[data-test="api-key-create-open"]')
        ->assertMissing('[data-test="api-key-rotate"]')
        ->click('[data-test="api-key-revoke"]')
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($page)->waitForText('API key revoked.');

    expect($apiKey->fresh()->revoked_at)->not->toBeNull();
});

it('does not reopen the secret dialog when navigating Back after acknowledge', function () {
    $user = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    signInForConfirmation($this, $user);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->fill('#api-key-create-form-name', 'Back Nav')
        ->assertSeeIn(PROJECT_PERMISSION_SELECT, 'Read')
        ->click('[data-test="api-key-create-submit"]');
    confirmBrowserIdentity($page)->waitForText('Copy the key for “Back Nav”');

    $secret = $page->value('[data-test="api-key-secret-value"]');

    $page->click('[data-test="api-key-secret-acknowledge"]')
        ->click('[data-test="api-key-secret-done"]')
        ->wait(1)
        ->assertMissing('[data-test="api-key-secret-dialog"]')
        ->assertScript(historyStateHidesSecret($secret), true);

    $page->click('nav a[href="/settings/profile"][data-size="sm"]')
        ->waitForText('Profile')
        ->wait(1);

    $page->script('() => { window.history.back(); return true; }');

    $page->waitForText('API keys')
        ->wait(1)
        ->assertMissing('[data-test="api-key-secret-dialog"]')
        ->assertScript(historyStateHidesSecret($secret), true)
        ->assertNoJavaScriptErrors();
});

it('caps Set all to Maximum available at each grantable ceiling', function () {
    config(['excubia.mcp_enabled' => true]);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    // Projects top out at Read even for SuperAdmin; reports can reach Write.
    visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-set-all"]')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Maximum available")')
        ->assertSeeIn(PROJECT_PERMISSION_SELECT, 'Read')
        ->assertSee('Highest you can grant: Read.')
        ->assertSeeIn(REPORT_PERMISSION_SELECT, 'Write')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("No access")')
        ->assertSeeIn(PROJECT_PERMISSION_SELECT, 'No access')
        ->assertSeeIn(REPORT_PERMISSION_SELECT, 'No access');
});

it('starts the create drawer on Name and opens field help by tap at 390px', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visit(route('api-keys.index', absolute: false))
        ->resize(390, 844)
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-form"]')
        ->assertScript('() => document.activeElement?.id === "api-key-create-form-name"', true)
        ->assertDontSee('Say what uses the key')
        ->click('[data-test="api-key-create-dialog"] button[aria-label="About the key name"]')
        ->assertSee('Say what uses the key')
        ->assertScript('() => { const box = document.querySelector(\'[data-slot="popover-content"]\').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; }', true)
        ->keys('[data-slot="popover-content"]', 'Escape')
        ->assertDontSee('Say what uses the key')
        ->assertNoJavaScriptErrors();
});

it('returns focus to the create button when the create dialog closes', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $page = visit(route('api-keys.index', absolute: false));
    $page->script("() => document.querySelector('[data-test=\"api-key-create-open\"]').focus()");
    $page->keys('[data-test="api-key-create-open"]', 'Enter')
        ->assertVisible('[data-test="api-key-create-dialog"]')
        ->keys('[data-test="api-key-create-dialog"]', 'Escape')
        ->wait(1);

    // #422 (reopened): the dialog opens from a plain button and used to leave focus on <body>.
    expect($page->script("() => document.activeElement?.getAttribute('data-test')"))->toBe('api-key-create-open');

    // A pointer open (Safari does not focus clicked buttons) and Cancel return focus too.
    $page->script('() => document.activeElement?.blur()');
    $page->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-create-dialog"]');
    $page->script('() => document.activeElement?.blur()');
    $page->click('[data-test="api-key-create-dialog"] button:has-text("Cancel")')->wait(1);

    expect($page->script("() => document.activeElement?.getAttribute('data-test')"))->toBe('api-key-create-open');
});
