<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateAiSettingsRequest;
use App\Http\Requests\Settings\UpdateSwitchSettingRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiUsageService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI settings split across Models (provider / prices) and Tools (tool toggles).
 */
class AiSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    /**
     * AI → Models: the assistant switch, provider and model from `.env`, and the prices section (#331).
     */
    public function edit(Request $request, AiUsageService $aiUsage): Response
    {
        /** @var User $user */
        $user = $request->user();
        $provider = (string) config('ai.default');
        $canManageTools = $user->can('update', Setting::class);
        $canManagePrices = $user->can('manageAlerts', Setting::class);

        return Inertia::render('settings/models', [
            'canManageTools' => $canManageTools,
            'canManagePrices' => $canManagePrices,
            'hasAiUsage' => $canManagePrices && $aiUsage->hasAnyUsage(),
            'isEnabled' => $this->settings->isAiEnabled(),
            'provider' => $provider,
            'model' => (string) config("ai.providers.{$provider}.models.text.default", ''),
        ]);
    }

    /**
     * AI → Tools: which tools the assistant and MCP may use (#320).
     */
    public function editTools(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/tools', [
            'settingsRevision' => $this->settings->revision(),
            'enabledTools' => $this->settings->aiEnabledTools(),
            'tools' => array_map(
                fn (string $name, string $class): array => ['name' => $name, 'kind' => $class::kind()->value, 'description' => (string) (new $class($user))->description()],
                array_keys(ExcubiaAssistantAgent::TOOLS),
                ExcubiaAssistantAgent::TOOLS,
            ),
        ]);
    }

    /**
     * AI → Models: turns the assistant on or off for the whole install.
     */
    public function updateModels(UpdateSwitchSettingRequest $request): RedirectResponse
    {
        $values = ['ai_enabled' => $request->boolean('isEnabled')];
        $this->settings->save($values);
        $this->logProjectSettingsUpdate($request, 'ai', $values);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('ai-settings.edit');
    }

    public function update(UpdateAiSettingsRequest $request): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        $this->logProjectSettingsUpdate($request, 'ai', $values);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('ai-tools.edit');
    }
}
