<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\Mcp\McpCimdSettingsService;
use App\Services\Mcp\McpOAuthSettingsService;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;
use Qiick\McpOAuth\RetiredEnvironmentGuard;

/** Preserves retired MCP OAuth opt-outs and lets the upgrade clear older config caches. */
final class LegacyMcpOAuthEnvironmentService
{
    private const array SWITCHES = [
        'MCP_OAUTH_ENABLED' => McpOAuthSettingsService::KEY,
        'MCP_OAUTH_CIMD_ENABLED' => McpCimdSettingsService::KEY,
    ];

    /** @return list<string> */
    public static function presentVariables(): array
    {
        return array_values(array_filter(array_keys(self::SWITCHES), Env::getRepository()->has(...)));
    }

    /** @return array<string, string> Setting key to the retired variable that kept it off. */
    public static function optOuts(): array
    {
        $optOuts = [];

        foreach (self::presentVariables() as $variable) {
            if (filter_var(Env::get($variable), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                $optOuts[self::SWITCHES[$variable]] = $variable;
            }
        }

        return $optOuts;
    }

    /** Runs after Laravel has selected the environment file and before package config loads. */
    public static function prepare(Application $app, ?string $command): void
    {
        RetiredEnvironmentGuard::allowCommands('excubia:record-build', 'vendor:publish', 'wayfinder:generate');

        if (! $app->configurationIsCached() || ! in_array($command, ['excubia:upgrade', 'config:clear'], true)) {
            return;
        }

        // A pre-RC cache may still hold the retired config keys. Only the commands
        // that discard that cache may ignore those keys in memory.
        $config = $app->make(Repository::class);
        $published = $config->array('mcp-oauth', []);
        Arr::forget($published, ['enabled', 'cimd.enabled']);
        $config->set('mcp-oauth', $published);
    }
}
