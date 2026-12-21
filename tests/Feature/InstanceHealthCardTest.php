<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Excubia\Laravel\ExcubiaHeartbeatCommand;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('sends the instance health snapshot only to an admin or super-admin', function (): void {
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

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Admin->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('instanceHealth'));

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));

    Role::findOrCreate('operator')->givePermissionTo(PermissionEnum::CanShowSystem->value);

    $this->actingAs(assignTestRole(User::factory()->create(), 'operator'))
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

it('treats numeric cache strings as a healthy Redis store and a recorded heartbeat', function (): void {
    Cache::swap(new Repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $cachedValue = parent::get($key);

            return is_int($cachedValue) ? (string) $cachedValue : $cachedValue;
        }
    }));
    Cache::put(ExcubiaHeartbeatCommand::CACHE_KEY, (string) now()->getTimestamp());

    $snapshot = app(InstanceHealthService::class)->snapshot();

    expect($snapshot)->not->toBeNull()
        ->and($snapshot['cache']['isReachable'])->toBeTrue()
        ->and($snapshot['scheduler']['lastRunAt'])->not->toBeNull()
        ->and($snapshot['scheduler']['isReadable'])->toBeTrue();
});

it('counts only available unreserved jobs as pending', function (): void {
    config(['queue.default' => 'database']);
    $now = now()->getTimestamp();
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now, 'created_at' => $now],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now, 'available_at' => $now, 'created_at' => $now],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now + 3600, 'created_at' => $now],
    ]);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    expect(app(InstanceHealthService::class)->snapshot()['queue']['pending'])->toBe(1);
});

it('caps the failed jobs count', function (): void {
    $failedJobs = [];

    for ($failedJobNumber = 0; $failedJobNumber <= InstanceHealthService::FAILED_JOBS_COUNT_CAP; $failedJobNumber++) {
        $failedJobs[] = [
            'uuid' => (string) Str::uuid(),
            'connection' => 'sync',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'failed',
            'failed_at' => now(),
        ];
    }

    DB::table('failed_jobs')->insert($failedJobs);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $queue = app(InstanceHealthService::class)->snapshot()['queue'];

    expect($queue['failed'])->toBe(InstanceHealthService::FAILED_JOBS_COUNT_CAP)
        ->and($queue['isFailedCapped'])->toBeTrue();
});

it('shows a capped failed-jobs count as a lower bound on the card', function (): void {
    $card = file_get_contents(resource_path('js/components/instance-health-card.tsx'));
    $english = json_decode((string) file_get_contents(resource_path('js/locales/en.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($card)->toContain("t('instanceHealth.failedCapped'")
        ->and($english['instanceHealth']['failedCapped'])->toBe('{{failed}}+');
});

it('sends the full configured build id', function (): void {
    $buildId = str_repeat('a', 40);
    config(['app.build' => $buildId]);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    expect(app(InstanceHealthService::class)->snapshot()['buildId'])->toBe($buildId);
});
