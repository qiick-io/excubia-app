<?php

declare(strict_types=1);

use App\Actions\PreserveLegacyMcpOAuthOptOutsAction;
use App\Console\Commands\UpgradeCommand;
use App\Models\Activity;
use App\Services\Mcp\McpCimdSettingsService;
use App\Services\Mcp\McpOAuthSettingsService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) {
        $joined = implode(' ', is_array($process->command) ? $process->command : [$process->command]);

        if (str_contains($joined, 'artisan config:clear')) {
            return Process::result("Configuration cache cleared successfully.\n");
        }

        if (str_contains($joined, 'rev-parse --is-inside-work-tree')) {
            return Process::result("true\n");
        }

        if (str_contains($joined, 'status --porcelain')) {
            return Process::result('');
        }

        throw new RuntimeException('Unexpected process: '.$joined);
    });
});

afterEach(function (): void {
    putenv('MCP_OAUTH_ENABLED');
    putenv('MCP_OAUTH_CIMD_ENABLED');
    unset($_ENV['MCP_OAUTH_ENABLED'], $_ENV['MCP_OAUTH_CIMD_ENABLED'], $_SERVER['MCP_OAUTH_ENABLED'], $_SERVER['MCP_OAUTH_CIMD_ENABLED']);
});

it('allows package registration during maintenance and refuses an ordinary boot with retired switches', function (): void {
    $application = new Application(base_path());
    $configuration = new Repository(['mcp-oauth' => ['mcp_enabled' => true]]);
    $application->instance('config', $configuration);
    putenv('MCP_OAUTH_CIMD_ENABLED=false');
    $_ENV['MCP_OAUTH_CIMD_ENABLED'] = 'false';

    try {
        expect(fn () => LegacyMcpOAuthEnvironmentService::prepare($application, null))
            ->toThrow(RuntimeException::class, 'Run php artisan excubia:upgrade --force');

        LegacyMcpOAuthEnvironmentService::prepare($application, 'excubia:upgrade');

        expect(require base_path('vendor/qiick/laravel-mcp-oauth/config/mcp-oauth.php'))->toBeArray()
            ->and($configuration->get('mcp-oauth.mcp_enabled'))->toBeFalse();

        $application['events']->dispatch('bootstrapped: '.RegisterProviders::class, [$application]);

        expect(LegacyMcpOAuthEnvironmentService::optOuts())->toBe([
            McpCimdSettingsService::KEY => 'MCP_OAUTH_CIMD_ENABLED',
        ]);
    } finally {
        putenv('MCP_OAUTH_CIMD_ENABLED');
        unset($_ENV['MCP_OAUTH_CIMD_ENABLED'], $_SERVER['MCP_OAUTH_CIMD_ENABLED']);
    }
});

it('carries retired environment opt-outs into durable settings and audits only the first upgrade', function (): void {
    config(['app.url' => 'https://excubia.example.com', 'cache.default' => 'database']);

    putenv('MCP_OAUTH_ENABLED=false');
    putenv('MCP_OAUTH_CIMD_ENABLED=off');
    $_ENV['MCP_OAUTH_ENABLED'] = 'false';
    $_ENV['MCP_OAUTH_CIMD_ENABLED'] = 'off';

    try {
        foreach (range(1, 2) as $attempt) {
            $this->artisan(UpgradeCommand::class, [
                '--force' => true,
                '--no-migrate' => true,
                '--no-permissions' => true,
            ])
                ->expectsOutputToContain('Legacy MCP OAuth opt-outs are preserved in Settings.')
                ->assertSuccessful();
        }
    } finally {
        putenv('MCP_OAUTH_ENABLED');
        putenv('MCP_OAUTH_CIMD_ENABLED');
        unset($_ENV['MCP_OAUTH_ENABLED'], $_ENV['MCP_OAUTH_CIMD_ENABLED'], $_SERVER['MCP_OAUTH_ENABLED'], $_SERVER['MCP_OAUTH_CIMD_ENABLED']);
    }

    expect(app(McpOAuthSettingsService::class)->isEnabled())->toBeFalse()
        ->and(app(McpCimdSettingsService::class)->isEnabled())->toBeFalse();

    foreach (['mcp_oauth_disabled' => 'MCP_OAUTH_ENABLED', 'mcp_cimd_disabled' => 'MCP_OAUTH_CIMD_ENABLED'] as $name => $variable) {
        $event = Activity::query()->where('event', $name)->where('properties->source', 'upgrade')->sole();
        expect($event->properties->get('legacy_variable'))->toBe($variable);
    }
});

it('rolls back the legacy settings batch if the audit cannot be saved', function (): void {
    config(['cache.default' => 'database']);

    Activity::creating(static function (Activity $activity): void {
        if ($activity->event === 'mcp_cimd_disabled') {
            throw new RuntimeException('Audit storage unavailable.');
        }
    });

    putenv('MCP_OAUTH_ENABLED=false');
    putenv('MCP_OAUTH_CIMD_ENABLED=false');
    $_ENV['MCP_OAUTH_ENABLED'] = 'false';
    $_ENV['MCP_OAUTH_CIMD_ENABLED'] = 'false';

    try {
        expect(fn () => app(PreserveLegacyMcpOAuthOptOutsAction::class)->execute(LegacyMcpOAuthEnvironmentService::optOuts()))
            ->toThrow(RuntimeException::class, 'Audit storage unavailable.');
    } finally {
        putenv('MCP_OAUTH_ENABLED');
        putenv('MCP_OAUTH_CIMD_ENABLED');
        unset($_ENV['MCP_OAUTH_ENABLED'], $_ENV['MCP_OAUTH_CIMD_ENABLED'], $_SERVER['MCP_OAUTH_ENABLED'], $_SERVER['MCP_OAUTH_CIMD_ENABLED']);
    }

    expect(app(McpOAuthSettingsService::class)->isEnabled())->toBeTrue()
        ->and(app(McpCimdSettingsService::class)->isEnabled())->toBeTrue();
});
