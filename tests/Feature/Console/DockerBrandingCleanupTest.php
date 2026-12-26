<?php

declare(strict_types=1);

use App\Models\Project;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

it('converts legacy webhook encryption before Docker caches normal configuration and checks outbound', function (): void {
    $entrypoint = File::get(base_path('docker/entrypoint.sh'));
    $conversion = 'OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true php artisan outbound:reencrypt --no-interaction';

    expect($entrypoint)->toContain($conversion."\nfi\n\nphp artisan optimize --no-interaction")
        ->toContain('php artisan outbound:check --no-interaction')
        ->and(strpos($entrypoint, $conversion))->toBeLessThan(strpos($entrypoint, 'php artisan outbound:check'));
});

it('purges legacy branding through the Docker migration path before startup', function (): void {
    $entrypoint = File::get(base_path('docker/entrypoint.sh'));
    $migrationBlock = <<<'SH'
if [ "${EXCUBIA_RUN_MIGRATIONS:-true}" != "false" ]; then
    php artisan config:clear --no-interaction
    php artisan migrate --force --no-interaction
    php artisan excubia:purge-legacy-branding --no-interaction
SH;
    expect($entrypoint)->toContain($migrationBlock);

    $public = Storage::fake('public');
    $local = Storage::fake('local');
    $projectSvg = 'project-logos/legacy.svgz';
    $brandingSvg = 'branding/legacy.svg';
    $brandingRaster = 'branding/keep.png';

    $public->put($projectSvg, 'legacy');
    $local->put($brandingSvg, 'legacy');
    $local->put($brandingRaster, 'raster');

    $project = Project::factory()->create(['logo_path' => $projectSvg]);
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['project_logo' => $brandingSvg, 'public_favicon' => $brandingRaster]);

    $this->artisan('excubia:purge-legacy-branding', ['--no-interaction' => true])->assertSuccessful();

    $public->assertMissing($projectSvg);
    $local->assertMissing($brandingSvg);
    $local->assertExists($brandingRaster);
    expect($project->refresh()->logo_path)->toBeNull()
        ->and($settings->all()['project_logo'])->toBeNull()
        ->and($settings->all()['public_favicon'])->toBe($brandingRaster);
});
