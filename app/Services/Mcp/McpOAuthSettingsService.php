<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Services\SettingsRepositoryService;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;

final readonly class McpOAuthSettingsService implements AdminSwitchContract
{
    public const string KEY = 'mcp_oauth_enabled';

    public function __construct(private SettingsRepositoryService $settings) {}

    public function isEnabled(): bool
    {
        // The settings package reads on the primary and keeps the memo scoped to one request.
        return $this->settings->all()[self::KEY] === true;
    }

    public function persist(bool $isEnabled): void
    {
        $this->settings->setMany([self::KEY => $isEnabled]);
    }
}
