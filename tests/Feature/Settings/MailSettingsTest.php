<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Instance → Mail: required by the fleet settings map; empty state until a writable form lands.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('renders the mail settings empty state for project settings managers', function () {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'ops@example.com',
        'mail.from.name' => 'Excubia',
    ]);

    $manager = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($manager)
        ->get(route('mail-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/mail')
            ->where('mailer', 'smtp')
            ->where('fromAddress', 'ops@example.com')
            ->where('fromName', 'Excubia'));
});

it('keeps mail settings behind can-manage-project-settings', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Admin->value))
        ->get(route('mail-settings.edit'))
        ->assertForbidden();
});

it('sends guests to login from mail settings', function () {
    $this->get(route('mail-settings.edit'))->assertRedirect(route('login'));
});
