<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateAppearanceSidebarSettingsRequest;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Main sidebar module order and visibility. The routes require `can-manage-project-settings`.
 */
class AppearanceSidebarSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(): Response
    {
        return Inertia::render('settings/sidebar', [
            'settingsRevision' => $this->settings->revision(),
            'project' => ['sidebar_modules' => $this->settings->sidebarModules()],
        ]);
    }

    public function update(UpdateAppearanceSidebarSettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logProjectSettingsUpdate($request, 'sidebar', $values);

        return to_route('appearance.sidebar.edit');
    }
}
