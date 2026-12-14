<?php

declare(strict_types=1);

use App\Services\ProjectSetupPromptService;

it('builds a setup prompt with non-secret context and never the push token', function () {
    $prompt = app(ProjectSetupPromptService::class)->forMonitoredProject(
        'Shop Front',
        'https://excubia.example.com/',
    );

    expect($prompt)
        ->toContain('Shop Front')
        ->toContain(ProjectSetupPromptService::COMPOSER_REQUIRE)
        ->toContain('EXCUBIA_APP_URL=https://excubia.example.com')
        ->toContain('EXCUBIA_APP_TOKEN')
        ->toContain(ProjectSetupPromptService::SCHEDULE_LINE)
        ->toContain('php artisan excubia:push')
        ->toContain('not Settings')
        ->and($prompt)->not->toContain('excubia_')
        ->and($prompt)->not->toMatch('/EXCUBIA_APP_TOKEN=/');
});
