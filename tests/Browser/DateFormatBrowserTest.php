<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

/**
 * Dates follow the app language and the user's timezone, not the browser's (#428).
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('formats dates in the app language and the user timezone, whatever the browser says', function () {
    $admin = assignTestRole(User::factory()->create(['locale' => 'en', 'timezone' => 'Europe/Rome']), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    activity()->causedBy($admin)->log('Browser check');
    Activity::query()->update(['created_at' => '2026-11-26 19:29:28']);

    // An Italian browser in New York: the page still says English and Rome time (20:29).
    visit(route('activity-logs.index', absolute: false))
        ->withLocale('it-IT')
        ->withTimezone('America/New_York')
        ->assertSee('Nov 26, 2026, 8:29 PM')
        ->assertDontSee('26/11/2026')
        ->assertNoJavaScriptErrors();
});

it('shows API key expiry in the user timezone, whatever the browser says (#614)', function () {
    $admin = assignTestRole(User::factory()->create(['locale' => 'en', 'timezone' => 'Europe/Rome']), RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);

    ApiKey::factory()->for($admin, 'owner')->create([
        'name' => 'Rome key',
        'expires_at' => '2026-11-20T10:00:00+00:00',
    ]);

    // An Italian admin in New York: the page still reads Rome time (11:00), not New York (5:00).
    visit(route('api-keys.index', absolute: false))
        ->withLocale('it-IT')
        ->withTimezone('America/New_York')
        ->assertSee('Rome key')
        ->assertSee('Nov 20, 2026, 11:00 AM')
        ->assertDontSee('Nov 20, 2026, 5:00 AM')
        ->assertNoJavaScriptErrors();
});
