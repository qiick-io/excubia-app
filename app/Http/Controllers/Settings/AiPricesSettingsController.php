<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateAiPricesSettingsRequest;
use App\Services\AiPriceService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → AI → Prices (#129): the editable price table per provider and model that turns the
 * AI usage of the projects into estimated costs, with the seeded defaults to restore. The routes
 * require `can-manage-alerts`.
 */
class AiPricesSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function edit(AiPriceService $prices, SettingsRepositoryService $settings): Response
    {
        return Inertia::render('settings/ai-prices', [
            'settingsRevision' => $settings->revision(),
            'prices' => $prices->prices(),
            'defaults' => $prices->defaults(),
            'updatedOn' => $prices->updatedOn(),
            'defaultsUpdatedOn' => AiPriceService::DEFAULTS_UPDATED_ON,
            'defaultsSources' => AiPriceService::SOURCES,
        ]);
    }

    public function update(UpdateAiPricesSettingsRequest $request, SettingsRepositoryService $settings): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $settings, $values);
        $this->logProjectSettingsUpdate($request, 'ai-prices', $values);

        return to_route('ai-prices.edit');
    }
}
