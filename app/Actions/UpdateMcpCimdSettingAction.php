<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\Mcp\McpCimdSettingsService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;

/** Records the operator's CIMD choice in the same transaction as the setting. */
final readonly class UpdateMcpCimdSettingAction
{
    public function __construct(private SettingsRepositoryService $settings, private AuditLoggerContract $audit) {}

    public function execute(bool $isEnabled, User $administrator): void
    {
        DB::transaction(function () use ($isEnabled, $administrator): void {
            $this->audit->record($isEnabled ? 'mcp_cimd_enabled' : 'mcp_cimd_disabled', $administrator, null, []);
            $this->settings->setMany([McpCimdSettingsService::KEY => $isEnabled]);
        });
    }
}
