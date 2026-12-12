<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Requests\Settings\UpdateSwitchSettingRequest;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

/**
 * Runtime and bootstrap cache status, the queue monitor link, the self-monitoring switch and the
 * permission cache flush. The routes require `can-manage-project-settings`.
 */
class PerformanceSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;

    public function edit(Request $request, SettingsRepositoryService $settings): Response
    {
        return Inertia::render('settings/performance', [
            'isSelfMonitoringEnabled' => $settings->isSelfMonitoringEnabled(),
            'status' => [
                'cacheStore' => (string) config('cache.default'),
                'queueConnection' => (string) config('queue.default'),
                'appEnv' => app()->environment(),
                'appDebug' => (bool) config('app.debug'),
            ],
            'bootstrap' => $this->bootstrapCacheStatus(),
            'links' => [
                'jobs' => $request->user()?->can(PermissionEnum::CanShowJobs->value) ? route('jobs.index') : null,
            ],
        ]);
    }

    /**
     * Turns self-monitoring (#84) on or off: the system project records this install's own telemetry.
     */
    public function update(UpdateSwitchSettingRequest $request, SettingsRepositoryService $settings): RedirectResponse
    {
        $values = ['self_monitoring' => $request->boolean('isEnabled')];
        $settings->save($values);
        $this->logProjectSettingsUpdate($request, 'performance', $values);
        // Queue workers registered the collectors when they booted: restart them to follow the switch.
        Artisan::call('queue:restart');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('performance.edit');
    }

    /**
     * Clears Spatie's role and permission cache.
     */
    public function flushSpatiePermissions(PermissionRegistrar $permissionRegistrar): RedirectResponse
    {
        $permissionRegistrar->forgetCachedPermissions();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Spatie permission cache flushed.')]);

        return to_route('performance.edit');
    }

    /**
     * Which Laravel bootstrap cache files exist in bootstrap/cache.
     *
     * @return array{configCached: bool, routesCached: bool, eventsCached: bool, packagesCached: bool}
     */
    private function bootstrapCacheStatus(): array
    {
        return [
            'configCached' => app()->configurationIsCached(),
            'routesCached' => app()->routesAreCached(),
            'eventsCached' => app()->eventsAreCached(),
            'packagesCached' => is_file(app()->getCachedPackagesPath()),
        ];
    }
}
