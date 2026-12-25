<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Qiick\Settings\Contracts\SettingsContract;

beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

dataset('settings forms', [
    'general' => ['project.edit', 'project.update', [
        'app_name' => 'Acme', 'reports_kept_per_project' => 10, 'stale_after_hours' => 12, 'pennant_stale_after_days' => 45, 'runtime_retention_days' => 7,
        'exceptions_retention_days' => 30, 'activity_keep_latest' => 500, 'activity_retention_days' => 400, 'activity_max_rows' => 20000,
    ]],
    'localization' => ['project.localization.edit', 'project.localization.update', ['default_language' => 'de']],
    'authentication & security' => ['project.security.edit', 'project.security.update', [
        'password_policy' => 'strong', 'breach_check' => '0', 'login_max_attempts' => 3, 'two_factor_required' => '0', 'oidc_enabled' => '0', 'oidc_jit_provisioning' => '0',
    ]],
    'appearance' => ['appearance.edit', 'appearance.update', ['default_appearance' => 'dark']],
    'sidebar' => ['appearance.sidebar.edit', 'appearance.sidebar.update', ['sidebar_modules' => '[{"id":"dashboard","enabled":true}]']],
    'integrations' => ['project.integrations.edit', 'project.integrations.update', [
        'webhook_url' => '',
        'channels' => array_fill_keys(['webhook', 'slack', 'telegram'], ['minimum_severity' => 'high', 'event_types' => ['finding.new']]),
    ]],
    'AI prices' => ['ai-prices.edit', 'ai-prices.update', ['prices' => [['provider' => 'acme', 'model' => 'model-a', 'input' => 1, 'output' => 2]]]],
    'AI tools' => ['ai-tools.edit', 'ai-tools.update', ['tools' => ['list-projects']]],
]);

it('refuses to overwrite settings that changed after the form was opened', function (string $editRoute, string $updateRoute, array $payload): void {
    $store = app(SettingsContract::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $openedRevision = $this->get(route($editRoute))->assertOk()->inertiaProps('settingsRevision');
    expect($openedRevision)->toBe($store->revision('app'));

    // Another administrator saves meanwhile.
    app(SettingsRepositoryService::class)->save(['app_name' => 'Saved by someone else']);
    $changedRevision = $store->revision('app');

    $this->put(route($updateRoute), [...$payload, 'settings_revision' => $openedRevision])
        ->assertSessionHasErrors(['settings_revision' => 'The settings changed after you opened this page. Reload the page, check the values and save again.']);
    expect($store->revision('app'))->toBe($changedRevision);

    // After a reload the form carries the new revision.
    $this->put(route($updateRoute), [...$payload, 'settings_revision' => (string) $changedRevision])->assertSessionHasNoErrors();
    expect($store->revision('app'))->toBeGreaterThan($changedRevision);
})->with('settings forms');
