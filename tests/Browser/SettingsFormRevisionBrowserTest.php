<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    signInForConfirmation($this, assignTestRole(User::factory()->create(['locale' => 'en']), RoleEnum::SuperAdmin->value));
});

// These two pages send their values without the shared form component.
it('refuses a stale save and accepts it after a reload', function (string $route, string $change, string $save, bool $needsConfirmation): void {
    $settings = app(SettingsRepositoryService::class);
    $refusal = 'The settings changed after you opened this page.';
    $page = visit(route($route, absolute: false))->click($change);
    $settings->save(['app_name' => 'Saved by someone else']);
    $revision = $settings->revision();

    $submit = function () use ($page, $save, $needsConfirmation): mixed {
        $page->click($save);

        return ($needsConfirmation ? confirmBrowserIdentity($page) : $page)->wait(1);
    };

    $submit()->waitForText($refusal)->assertNoAccessibilityIssues();
    $submit()->assertSee($refusal);
    expect($settings->revision())->toBe($revision);

    $page->refresh()->click($change);
    $submit()->assertDontSee($refusal);
    expect($settings->revision())->toBe($revision + 1);

    // The form adopts the revision of its own save.
    $page->click($change);
    $submit()->assertDontSee($refusal)->assertNoJavaScriptErrors();
    expect($settings->revision())->toBe($revision + 2);
})->with([
    'AI tools' => ['ai-tools.edit', '#tool-list-projects', '[data-test="ai-settings-save"]', true],
    'AI prices' => ['ai-prices.edit', 'button:has-text("Restore")', 'main form button[type="submit"]', false],
]);
