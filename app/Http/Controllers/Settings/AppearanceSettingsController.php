<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\SaveBrandingFilesAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateAppearanceSettingsRequest;
use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Project appearance: theme preset, optional brand colours and the default theme for visitors
 * without a personal choice.
 * The routes require `can-manage-project-settings`.
 */
class AppearanceSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly ThemePresetService $themePresets,
    ) {}

    public function edit(): Response
    {
        return Inertia::render('settings/appearance', [
            'settingsRevision' => $this->settings->revision(),
            'appearance' => [
                'theme_preset' => $this->settings->themePreset(),
                'project_color' => $this->settings->projectColor(),
                'project_color_dark' => $this->settings->projectColorDark(),
                'default_appearance' => $this->settings->defaultAppearance(),
                'theme_presets' => $this->themePresets->catalog(),
                'brand_passes_aa' => $this->themePresets->current()['brandPassesAa'],
                'branding' => $this->settings->brandingUrls(),
            ],
        ]);
    }

    public function update(UpdateAppearanceSettingsRequest $request, SaveBrandingFilesAction $saveBranding): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $values += $saveBranding->execute($request->brandingUploads(), $request->brandingRemovals());
        $this->logProjectSettingsUpdate($request, 'appearance', $values);

        return to_route('appearance.edit');
    }
}
