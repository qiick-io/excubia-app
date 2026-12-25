<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateProjectLocalizationSettingsRequest;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Localization project settings: the default UI language. The routes require `can-manage-project-settings`.
 */
class ProjectLocalizationSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(): Response
    {
        return Inertia::render('settings/localization', [
            'settingsRevision' => $this->settings->revision(),
            'project' => ['default_language' => $this->settings->defaultLanguage()],
            'availableLocales' => config('i18n.available_locales', ['en' => 'English']),
        ]);
    }

    public function update(UpdateProjectLocalizationSettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logProjectSettingsUpdate($request, 'localization', $values);

        return to_route('project.localization.edit');
    }
}
