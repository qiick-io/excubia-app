<?php

declare(strict_types=1);

use App\Actions\StorePushedRuntimeAction;
use App\Actions\StoreSystemTelemetryAction;
use App\Enums\RuntimeTypeEnum;
use App\Models\Project;
use App\Services\SelfMonitoringService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\SystemProjectSeeder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Qiick\Excubia\Contracts\DiskSpaceContract;
use Qiick\Excubia\Contracts\ServerResourcesContract;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Laravel\LocalTelemetryService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The system project records this install's own runtime and exceptions (#84): the core's
 * buffers on this app are moved into the system project, with no HTTP push. Its runtime types
 * come from `EXCUBIA_SELF_MONITORING_TYPES` or the core's defaults (#219), and the telemetry run
 * takes the `server` and `health` samples that `excubia:push-runtime` takes elsewhere (#220).
 *
 * The drain tests record only `requests`, so no machine sample is mixed into their counts.
 */
beforeEach(function () {
    $this->storage = sys_get_temp_dir().'/excubia-self-'.uniqid();
    File::makeDirectory($this->storage, recursive: true);
    app()->useStoragePath($this->storage);
    config(['excubia.self_monitoring_types' => 'requests', 'cache.stores.file' => ['driver' => 'array']]);
});

afterEach(function () {
    File::deleteDirectory($this->storage);
});

function bufferSystemTelemetry(): void
{
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['self_monitoring' => true]);
    app(SelfMonitoringService::class)->register(app());

    $request = Request::create('/dashboard');
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('dashboard'));

    for ($requestNumber = 0; $requestNumber < 3; $requestNumber++) {
        event(new RequestHandled($request, new Response));
    }

    reportSystemExceptions(2);
    $settings->setMany(['self_monitoring' => false]);
}

function reportSystemExceptions(int $count): void
{
    for ($occurrence = 0; $occurrence < $count; $occurrence++) {
        report(new RuntimeException('Boom for someone@example.test'));
    }

    app()->terminate();
}

function drainSystemExceptions(): int
{
    return app(LocalTelemetryService::class)->drain(
        app(),
        app(SelfMonitoringService::class)->options(app()),
        static fn (): bool => true,
        static fn (): bool => true,
        shouldSample: false,
    )->exceptions;
}

it('moves the buffered runtime and exceptions into the system project', function () {
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();
    bufferSystemTelemetry();

    expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 1, 'exceptions' => 1]);

    expect($project->runtimeAggregates()->sole()->dimensions['route'])->toBe('dashboard')
        ->and($project->exceptionGroups()->sole())->count->toBe(2)->message->toBe('Boom for [email]');

    // The batches are gone: a second run stores nothing.
    $this->artisan('excubia:system-telemetry')->assertSuccessful();
    expect($project->runtimeAggregates()->sole()->count)->toBe(3);
});

it('keeps the buffers while there is no enabled system project', function () {
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();
    $project->update(['is_enabled' => false]);
    bufferSystemTelemetry();

    expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 0, 'exceptions' => 0]);

    $project->update(['is_enabled' => true]);
    expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 1, 'exceptions' => 1]);
});

it('leaves pending telemetry untouched while the shipped configuration is invalid', function () {
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();
    bufferSystemTelemetry();

    $basePath = app()->basePath();
    $fixture = $this->storage.'/'.SelfMonitoringService::CONFIG_PATH;
    File::ensureDirectoryExists(dirname($fixture));
    File::put($fixture, '{"runtime":{"enabled":"invalid"}}');

    app()->setBasePath($this->storage);
    try {
        expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 0, 'exceptions' => 0]);
    } finally {
        app()->setBasePath($basePath);
    }

    expect($project->runtimeAggregates()->exists())->toBeFalse()
        ->and($project->exceptionGroups()->exists())->toBeFalse()
        ->and(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 1, 'exceptions' => 1]);
});

it('propagates a storage failure and retries the buffered batches', function () {
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();
    bufferSystemTelemetry();

    $storage = app(StorePushedRuntimeAction::class);
    $failure = new RuntimeException('Runtime storage unavailable');
    $this->mock(StorePushedRuntimeAction::class)->shouldReceive('execute')->once()->andThrow($failure);

    expect(fn () => app(StoreSystemTelemetryAction::class)->execute())->toThrow($failure);
    expect($project->runtimeAggregates()->exists())->toBeFalse()
        ->and($project->exceptionGroups()->exists())->toBeFalse();

    app()->instance(StorePushedRuntimeAction::class, $storage);
    expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 1, 'exceptions' => 1])
        ->and($project->runtimeAggregates()->sole()->count)->toBe(3)
        ->and($project->exceptionGroups()->sole()->count)->toBe(2)
        ->and(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 0, 'exceptions' => 0]);
});

it('propagates a core buffer failure even though the shipped configuration is valid', function () {
    $this->seed(SystemProjectSeeder::class);
    bufferSystemTelemetry();

    $runtimePath = storage_path('excubia/runtime');
    $heldBuffer = $this->storage.'/held-runtime';
    expect(File::moveDirectory($runtimePath, $heldBuffer))->toBeTrue();
    try {
        File::put($runtimePath, 'A file is blocking the runtime buffer directory.');
        expect(fn () => app(StoreSystemTelemetryAction::class)->execute())
            ->toThrow(InvalidConfigurationException::class, 'The runtime buffer directory could not be created.');
    } finally {
        File::delete($runtimePath);
        File::moveDirectory($heldBuffer, $runtimePath);
    }

    expect(app(StoreSystemTelemetryAction::class)->execute())->toBe(['runtime' => 1, 'exceptions' => 1]);
});

it('registers the core collectors on the app only when self-monitoring is on', function () {
    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => false]);
    app(SelfMonitoringService::class)->register(app());
    reportSystemExceptions(1);
    expect(drainSystemExceptions())->toBe(0);

    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => true]);
    app(SelfMonitoringService::class)->register(app());
    reportSystemExceptions(1);
    expect(drainSystemExceptions())->toBe(1);
});

it('registers no collector before the first migration created the settings table', function () {
    Schema::drop('settings');

    app(SelfMonitoringService::class)->register(app());
    reportSystemExceptions(1);

    expect(drainSystemExceptions())->toBe(0);
});

/**
 * Fixed machine readings, so no test reads the real host.
 */
function fakeServerReadings(): void
{
    app()->instance(ServerResourcesContract::class, new class implements ServerResourcesContract
    {
        public function loadAverages(): ?array
        {
            return [0.5, 0.4, 0.3];
        }

        public function cpuCoreCount(): ?int
        {
            return 4;
        }

        public function memory(): ?array
        {
            return ['usedBytes' => 1024 * 1048576, 'totalBytes' => 4096 * 1048576];
        }

        public function cpuLimit(): ?float
        {
            return null;
        }

        public function isContainer(): bool
        {
            return false;
        }
    });
    app()->instance(DiskSpaceContract::class, new class implements DiskSpaceContract
    {
        public function usedPercent(string $directory): ?int
        {
            return 25;
        }

        public function usage(string $directory): ?array
        {
            return ['usedBytes' => 10 * 1073741824, 'totalBytes' => 40 * 1073741824];
        }
    });
}

it('turns on every type the installed core collects and the app stores by default, cache sampled', function () {
    config(['excubia.self_monitoring_types' => null]);
    $selection = app(SelfMonitoringService::class)->typeSelection();
    $types = collect($selection['types'])->keyBy('type');

    expect($selection['source'])->toBe('default')
        ->and($selection['unknown'])->toBe([])
        ->and($types->every(fn (array $type): bool => $type['isEnabled']))->toBeTrue()
        ->and($types->keys()->all())->toContain('requests', 'queueWait', 'mail', 'notifications', 'logLevels', 'deprecations', 'duplicateQueries', 'commands', 'server', 'health')
        ->and($types['cache']['sampleRate'])->toBe(0.1)
        ->and($types->count())->toBe(collect(app(LocalTelemetryService::class)->runtimeTypes())
        ->filter(fn ($type): bool => RuntimeTypeEnum::tryFrom($type->value) !== null)->count());

    $options = app(SelfMonitoringService::class)->options(app());

    expect($options->enabledTypes)->toContain('server', 'health', 'command')
        ->and($options->sampleRates['cache'])->toBe(0.1);
});

it('reads the types from EXCUBIA_SELF_MONITORING_TYPES, not from the shipped file an upgrade overwrites', function () {
    // The shipped file only switches runtime and exceptions on: the types never live in it.
    $shipped = json_decode((string) file_get_contents(base_path(SelfMonitoringService::CONFIG_PATH)), true, flags: JSON_THROW_ON_ERROR);
    expect($shipped['runtime'])->toBe(['enabled' => true]);

    config(['excubia.self_monitoring_types' => ' server, health ,notification, typo ']);
    $service = app(SelfMonitoringService::class);
    $selection = $service->typeSelection();
    $options = $service->options(app());

    expect($selection['source'])->toBe('environment')
        ->and($selection['unknown'])->toBe(['typo'])
        ->and(collect($selection['types'])->where('isEnabled', true)->pluck('type')->all())->toBe(['notifications', 'server', 'health'])
        ->and($options->enabledTypes)->toBe(['notification', 'server', 'health']);

    config(['excubia.self_monitoring_types' => 'all']);
    expect(collect($service->typeSelection()['types'])->every(fn (array $type): bool => $type['isEnabled']))->toBeTrue();
});

it('stores a server sample of this machine on the system project', function () {
    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => true]);
    config(['excubia.self_monitoring_types' => 'server']);
    Date::setTestNow('2026-11-09 10:15:30');
    fakeServerReadings();
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();

    $this->artisan('excubia:system-telemetry')->assertSuccessful();

    $server = $project->runtimeAggregates()->where('type', 'server')->sole();

    expect($server->bucket->toIso8601ZuluString())->toBe('2026-11-09T10:15:00Z')
        ->and($server->dimensions['server'])->toMatch('/^[0-9a-f]{12}$/')
        ->and($server->metrics['memoryUsedMb'])->toBe(1024)
        ->and($server->metrics['diskTotalGb'])->toEqual(40)
        ->and($project->runtimeAggregates()->where('type', '!=', 'server')->exists())->toBeFalse();
});

it('stores one health sample per check and minute on the system project', function () {
    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => true]);
    config(['excubia.self_monitoring_types' => 'health']);
    Date::setTestNow('2026-11-09 10:15:30');
    fakeServerReadings();
    $this->seed(SystemProjectSeeder::class);
    $project = Project::query()->where('is_system', true)->sole();

    $this->artisan('excubia:system-telemetry')->assertSuccessful();
    // The second run of the same minute takes no second sample.
    $this->artisan('excubia:system-telemetry')->assertSuccessful();

    $health = $project->runtimeAggregates()->where('type', 'health')->get();

    expect($health->pluck('dimensions.checkId')->sort()->values()->all())->toBe([
        'laravel-cache',
        'laravel-database',
        'laravel-disk-space',
        'laravel-maintenance-mode',
        'laravel-queue-backlog',
        'laravel-queue-workers',
        'laravel-redis-memory',
        'laravel-scheduler-heartbeat',
        'laravel-storage',
    ])
        ->and($health->every(fn ($aggregate): bool => $aggregate->count === 1))->toBeTrue()
        ->and($health->pluck('metrics.status')->unique()->diff(['pass', 'warn', 'fail', 'skipped'])->all())->toBe([]);
});

it('takes no machine sample when self-monitoring is off', function () {
    app(SettingsRepositoryService::class)->setMany(['self_monitoring' => false]);
    config(['excubia.self_monitoring_types' => 'server,health']);
    fakeServerReadings();
    $this->seed(SystemProjectSeeder::class);

    $this->artisan('excubia:system-telemetry')->assertSuccessful();

    expect(Project::query()->where('is_system', true)->sole()->runtimeAggregates()->exists())->toBeFalse();
});
