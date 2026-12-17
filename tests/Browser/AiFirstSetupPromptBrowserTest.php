<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';
require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * Screenshots the first-project push-token dialog with Ask your AI for the AI-first
 * ergonomics adoption PR (light, dark, 390px).
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('shows the push token dialog with Ask your AI after creating a project', function (string $mode, int $width, int $height, string $filename): void {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $page = visitA11y('/projects/create', $mode)
        ->resize($width, $height)
        ->assertSeeIn('[role="dialog"]', 'New project')
        ->fill('#project_name', 'Shop Front')
        ->press('Create project');
    confirmBrowserIdentity($page)
        ->waitForText('Ask your AI')
        ->assertSeeIn('[role="dialog"]', 'Ask your AI')
        ->assertSeeIn('[role="dialog"]', 'EXCUBIA_APP_TOKEN')
        ->assertSeeIn('[role="dialog"]', 'composer require qiick/excubia-core')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: $filename);
})->with([
    'light' => ['light', 1440, 900, 'ai-first-push-token-light'],
    'dark' => ['dark', 1440, 900, 'ai-first-push-token-dark'],
    'mobile' => ['light', 390, 844, 'ai-first-push-token-390'],
]);
