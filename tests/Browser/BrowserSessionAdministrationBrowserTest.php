<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

it('shows the scope of administrative session termination before confirmation', function (string $appearance) {
    $this->seed(PermissionSeeder::class);
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $page = visit(route('login', absolute: false));

    if ($appearance === 'dark') {
        $page->inDarkMode();
    } else {
        $page->inLightMode();
    }

    $page->type('email', $administrator->email)
        ->type('password', 'password')
        ->press('Log in')
        ->navigate(route('users.index', absolute: false))
        ->click('[aria-label="Sign out all users"]')
        ->assertSee('Everyone will need to sign back in, including you.')
        ->press('Cancel')
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
