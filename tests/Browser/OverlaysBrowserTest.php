<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;

/**
 * Overlays opened without a Radix trigger (#456): a visible close on a phone and focus never left
 * on <body> when they close.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('closes the assistant panel with a visible button on a phone and keeps focus on the page', function () {
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $page = visit(route('dashboard', absolute: false))->resize(390, 844);
    // Nothing focused when the shortcut opens it: focus must land on the page, not <body>.
    $page->script("() => { document.activeElement?.blur(); document.dispatchEvent(new KeyboardEvent('keydown', { key: 'j', metaKey: true, ctrlKey: true, bubbles: true })); }");
    $page->assertVisible('[role="dialog"] button[aria-label="Close"]')
        ->click('[role="dialog"] button[aria-label="Close"]')
        ->wait(1)
        ->assertNotPresent('[role="dialog"]');

    expect($page->script('() => document.activeElement?.id'))->toBe('main-content');
});
