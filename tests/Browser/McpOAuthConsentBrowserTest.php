<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Support\Selector;
use Qiick\McpOAuth\McpOAuthServer;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('previews only the final selection after rapid scope changes', function (string $mode): void {
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create($mode === 'dark' ? ['password' => null] : []);
    signInForConfirmation($this, assignTestRole($user, RoleEnum::SuperAdmin->value));

    Route::get('/mcp-consent-callback', static fn (): string => 'Consent callback');
    $discovery = visit('/.well-known/oauth-protected-resource/mcp')->assertSee('resource');
    $callback = $discovery->script('window.location.origin').'/mcp-consent-callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Preview client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    $authorize = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use reports:write',
    ]);

    $browser = visit($authorize);
    $page = ($mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode())
        ->waitForText('This client can read report history');
    $page->script(<<<'JS'
        () => {
            const schedule = window.setTimeout.bind(window);
            const cancel = window.clearTimeout.bind(window);
            const fetch = window.fetch.bind(window);
            const pending = new Map();
            const scopes = [];
            let timerId = 1000000;

            window.setTimeout = (callback, delay, ...args) => {
                if (delay !== 350) return schedule(callback, delay, ...args);
                pending.set(++timerId, () => callback(...args));
                return timerId;
            };
            window.clearTimeout = (id) => {
                if (!pending.delete(id)) cancel(id);
            };
            window.fetch = (input, options) => {
                const url = new URL(input, location.origin);
                if (url.pathname === '/oauth/authorize/effective-access') {
                    scopes.push(url.searchParams.getAll('scopes[]'));
                }
                return fetch(input, options);
            };
            window.consentPreview = {
                scopes,
                run() {
                    for (const callback of pending.values()) callback();
                    pending.clear();
                },
            };
        }
        JS);

    $picker = '[data-test="api-key-set-all"]';
    $read = Selector::getByRoleSelector('option', ['name' => 'Read', 'exact' => true]);
    $write = Selector::getByRoleSelector('option', ['name' => 'Write', 'exact' => true]);
    $none = Selector::getByRoleSelector('option', ['name' => 'No access', 'exact' => true]);
    $summary = '[data-test="mcp-oauth-consent"] [aria-live="polite"]';
    $formHeight = "() => document.querySelector('[data-test=\"mcp-oauth-consent\"]').offsetHeight";
    $initialHeight = $page->script($formHeight);
    // The summary keeps its box and its previous text while a new selection waits for its answer.
    $page->click($picker)->click($read)
        ->assertAttribute($summary, 'aria-busy', 'true')
        ->assertSeeIn($summary, 'This client can read report history')
        ->assertScript($formHeight, $initialHeight)
        ->click($picker)->click($none)
        ->assertSeeIn($summary, 'No access')
        ->assertScript($formHeight, $initialHeight)
        ->click($picker)->click($write)
        ->assertScript('() => window.consentPreview.scopes.length', 0);

    $page->script('() => window.consentPreview.run()');

    $page->waitForText('This client can read report history')
        ->assertAttribute($summary, 'aria-busy', 'false')
        ->assertScript($formHeight, $initialHeight)
        ->assertScript('() => window.consentPreview.scopes', [['reports:write']]);
    $page->press('Connect')
        ->waitForText('Confirm it’s you')
        ->assertScript("() => document.documentElement.classList.contains('dark')", $mode === 'dark');

    if ($mode === 'dark') {
        $page->waitForText('No eligible confirmation method is available for this action.')
            ->assertScript(<<<'JS'
                () => {
                    const dialog = document.querySelector('[role="alertdialog"]');
                    const cancel = dialog.querySelector('[data-step-up-cancel]');
                    const link = dialog.querySelector('a');
                    return document.activeElement === cancel
                        && link.parentElement === cancel.parentElement
                        && link.classList.contains('bg-primary')
                        && link.textContent.trim() === 'Account recovery'
                        && link.href === new URL('/settings/passkeys/recover', window.location.origin).href
                        && dialog.querySelector('[role="status"]').classList.contains('text-warning');
                }
                JS, true);
    } else {
        $page->assertVisible('[role="alertdialog"] input[autocomplete="current-password"]');
    }

    $page->page()->locator(':focus')->press('Escape');
    $page->assertVisible('[data-test="mcp-oauth-consent"] button[type="submit"]:focus')
        ->assertScript('() => window.consentPreview.scopes', [['reports:write']]);

    $page->press('Connect');
    if ($mode === 'light') {
        confirmBrowserIdentity($page)->waitForText('Consent callback')
            ->assertPathIs('/mcp-consent-callback')
            ->assertQueryStringHas('code');

        return;
    }

    $page->waitForText('Account recovery');
    $page->page()->locator(':focus')->press('Tab');
    $page->assertScript('() => document.activeElement?.textContent?.trim()', 'Account recovery');
    $page->page()->locator(':focus')->press('Enter');
    $page->waitForText('Contact your Excubia administrator')
        ->assertPathIs('/settings/passkeys/recover')
        ->navigate('/settings/security')
        ->waitForText('Confirm it’s you')
        ->assertPathIs('/user/confirm-password')
        ->press('Sign out and reset password')
        ->waitForText('Forgot password')
        ->assertPathIs('/forgot-password');
})->with(['light', 'dark']);
