<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Excubia\Laravel\ExcubiaHeartbeatCommand;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('sends the instance health snapshot only to a viewer who may open the System page', function (): void {
    Cache::put(ExcubiaHeartbeatCommand::CACHE_KEY, now()->getTimestamp());

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->has('instanceHealth')
            ->has('instanceHealth.queue.pending')
            ->has('instanceHealth.scheduler.lastRunAt')
            ->where('instanceHealth.scheduler.isReadable', true)
            ->missing('instanceHealth.queue.connection')
            ->where('instanceHealth.excubiaUrl', null));

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});

it('marks a missing scheduler heartbeat as never ran, not unreadable', function (): void {
    Cache::forget(ExcubiaHeartbeatCommand::CACHE_KEY);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceHealth.scheduler.lastRunAt', null)
            ->where('instanceHealth.scheduler.isReadable', true));
});

it('keeps the dashboard up when the health snapshot cannot be cached', function (): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('instanceHealth.status'));
});
