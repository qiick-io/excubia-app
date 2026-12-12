<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\MaintenanceWindow;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * The registry date picker replaces the native date inputs (#428): typed in the app's language,
 * not the browser's, and submitted in the wire format the server validates.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('adds a one-off maintenance window typed in the date picker', function () {
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => 'en']), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    visit(route('projects.view', [$project->slug, 'alerts'], false))
        ->withLocale('it-IT')
        ->withTimezone('Europe/Rome')
        ->click('Add window')
        ->fill('#window_name', 'Upgrade')
        ->fill('Starts at', '12/31/2099 02:00')
        ->fill('Ends at', '12/31/2099 03:00')
        ->click('[role="dialog"] button[type="submit"]')
        ->waitForText('Maintenance window added.')
        ->assertNoJavaScriptErrors();

    $window = MaintenanceWindow::query()->where('name', 'Upgrade')->sole();
    // Wall times in the window's zone (the browser's, Europe/Rome, by default), stored in UTC.
    expect($window->timezone)->toBe('Europe/Rome')
        ->and($window->starts_at?->toIso8601ZuluString())->toBe('2099-12-31T01:00:00Z')
        ->and($window->ends_at?->toIso8601ZuluString())->toBe('2099-12-31T02:00:00Z');
});

it('creates a weekly maintenance window with a validated time of day', function () {
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => 'en']), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    visit(route('projects.view', [$project->slug, 'alerts'], false))
        ->click('Add window')
        ->fill('#window_name', 'Weekly maintenance')
        ->click('Weekly')
        ->click('label[for=window_weekday_1]')
        ->fill('[name="start_time"]', '25:00')
        ->click('[role="dialog"] button[type="submit"]')
        ->assertSee('Enter a valid 24-hour time such as 14:30.')
        ->fill('[name="start_time"]', '09:30')
        ->click('[role="dialog"] button[type="submit"]')
        ->waitForText('Maintenance window added.')
        ->assertNoJavaScriptErrors();

    $window = MaintenanceWindow::query()->where('name', 'Weekly maintenance')->sole();
    expect($window->weekdays)->toBe([1])
        ->and(substr((string) $window->start_time, 0, 5))->toBe('09:30');
});

it('filters the activity log by date and clears the filter again', function () {
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => 'en']), RoleEnum::SuperAdmin->value));

    // The date is a range field of the filter bar: today twice picks a one-day range.
    $today = now()->toDateString();
    $page = visit(route('activity-logs.index', absolute: false))
        ->click('button:has-text("Filters")')
        ->click('[role="option"]:has-text("Date")')
        ->click('button[aria-label$=", Date"]')
        // The open range shows two months; the next month's leading days include today again.
        ->click('.rdp-today:not(.rdp-outside) button')
        ->click('.rdp-today:not(.rdp-outside) button')
        ->wait(1)
        ->assertQueryStringHas('date_from', $today)
        ->assertQueryStringHas('date_to', $today);

    // #428 review: removing the filter drops both bounds from the URL instead of keeping them.
    $page->click('button[aria-label^="Remove filter Date:"]')
        ->wait(1)
        ->assertQueryStringMissing('date_from')
        ->assertQueryStringMissing('date_to')
        ->assertNoJavaScriptErrors();
});
