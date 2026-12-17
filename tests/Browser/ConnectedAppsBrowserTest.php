<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('shows a pending revocation until refresh and offers confirmation for admin revocation', function (): void {
    $this->seed(PermissionSeeder::class);
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $member = User::factory()->create(['first_name' => 'Casey', 'last_name' => 'Reader']);
    $client = Passport::client()->forceFill([
        'id' => (string) Str::uuid(), 'name' => 'Monitoring client', 'provider' => 'users',
        'redirect_uris' => ['https://client.example.com/callback'], 'grant_types' => ['authorization_code'], 'revoked' => false,
    ]);
    $client->save();
    $attributes = [
        'organisation_id' => $admin->organisation_id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => $client->getKey(),
    ];
    $grant = ApiKey::factory()->create($attributes + ['owner_id' => $admin->id]);
    ApiKey::factory()->create($attributes + ['owner_id' => $member->id]);
    signInForConfirmation($this, $admin);

    $page = visit('/settings/connected-apps')->waitForText('Monitoring client');
    $page->page()->getByRole('button', ['name' => 'Revoke access'])->click();
    DB::table('oauth_pending_revocations')->insert([
        'id' => (string) Str::uuid(), 'grant_id' => $grant->public_id, 'client_id' => $client->getKey(),
        'user_identifier' => (string) $admin->id, 'reason' => 'user', 'leased_until' => now()->addMinute(), 'created_at' => now(),
    ]);
    $page->page()->getByRole('alertdialog')->getByRole('button', ['name' => 'Revoke access'])->click();
    confirmBrowserIdentity($page)->waitForText('Revocation pending')->assertSee('Credentials are disabled.');
    $page->press('Refresh list')->waitForText('Revocation is pending.');

    $this->travel(2)->minutes();
    $this->artisan('mcp-oauth:complete-revocations')->assertSuccessful();
    $page->press('Refresh list')->waitForText('Revoked by you')->assertDontSee('Revocation pending');

    $page->page()->getByRole('tab', ['name' => 'Organisation grants'])->click();
    $page->waitForText('1 active, 1 revoked')->waitForText('Casey Reader');
    $page->assertQueryStringHas('tab', 'admin');
    $page->page()->getByRole('button', ['name' => 'Revoke access'])->click();
    $page->waitForText('Confirm it’s you')->waitForText('No eligible confirmation method is available for this action.');
});

it('wires Connected apps tab aria-controls and restores the admin tab from history and reload', function (): void {
    $this->seed(PermissionSeeder::class);
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $member = User::factory()->create(['first_name' => 'Casey', 'last_name' => 'Reader']);
    $client = Passport::client()->forceFill([
        'id' => (string) Str::uuid(), 'name' => 'Monitoring client', 'provider' => 'users',
        'redirect_uris' => ['https://client.example.com/callback'], 'grant_types' => ['authorization_code'], 'revoked' => false,
    ]);
    $client->save();
    $attributes = [
        'organisation_id' => $admin->organisation_id,
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => $client->getKey(),
    ];
    ApiKey::factory()->create($attributes + ['owner_id' => $admin->id]);
    ApiKey::factory()->create($attributes + ['owner_id' => $member->id]);
    $this->actingAs($admin);

    $page = visit('/settings/connected-apps')->waitForText('Monitoring client');

    $page->assertAttribute('[data-test="connected-apps-tab-personal"]', 'aria-controls', 'connected-apps-panel-personal')
        ->assertPresent('#connected-apps-panel-personal');

    // Pest Browser keys() does not deliver Space to the React handler on this Link-backed
    // tab; dispatch the same keydown the handler listens for after focusing the control.
    $page->script('() => {
        const tab = document.querySelector("[data-test=connected-apps-tab-admin]");
        tab.focus();
        tab.dispatchEvent(new KeyboardEvent("keydown", { key: " ", code: "Space", bubbles: true, cancelable: true }));
        return true;
    }');
    $page->waitForText('2 active, 0 revoked')
        ->waitForText('Casey Reader')
        ->assertQueryStringHas('tab', 'admin')
        ->assertAttribute('[data-test="connected-apps-tab-admin"]', 'aria-controls', 'connected-apps-panel-admin')
        ->assertPresent('#connected-apps-panel-admin');

    $page->script('() => { window.history.back(); return true; }');
    $page->waitForText('Monitoring client')
        ->assertQueryStringMissing('tab')
        ->assertAttribute('[data-test="connected-apps-tab-personal"]', 'aria-controls', 'connected-apps-panel-personal');

    $page->script('() => {
        const tab = document.querySelector("[data-test=connected-apps-tab-admin]");
        tab.focus();
        tab.dispatchEvent(new KeyboardEvent("keydown", { key: " ", code: "Space", bubbles: true, cancelable: true }));
        return true;
    }');
    $page->waitForText('Casey Reader')
        ->assertQueryStringHas('tab', 'admin');

    $page->refresh()
        ->waitForText('Casey Reader')
        ->assertQueryStringHas('tab', 'admin')
        ->assertPresent('#connected-apps-panel-admin');
});
