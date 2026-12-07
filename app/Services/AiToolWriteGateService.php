<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Whether the write tools may run (#320), as externa-core's `AiToolWriteGateService` under the
 * qiick rule "AI writes are on by default" (app-ui `docs/ai-backend.md`):
 * - `EXCUBIA_AI_WRITE_ENABLED` (default on) is the switch for every surface;
 * - over MCP, `EXCUBIA_MCP_WRITE_ENABLED` (default on) and the tool's resource
 *   write scope must allow it too. The resource scope is the owner's consent;
 * - Settings → AI → Tools turns single tools off (SettingsRepositoryService::aiEnabledTools()).
 *
 * The acting user's permissions are checked by each tool, exactly as in the UI.
 */
class AiToolWriteGateService
{
    public function isWriteEnabled(): bool
    {
        return (bool) config('excubia.ai_write_enabled');
    }

    /**
     * Both switches must be on before a resource scope can expose a write tool.
     */
    public function isMcpWriteEnabled(): bool
    {
        return $this->isWriteEnabled()
            && (bool) config('excubia.mcp_write_enabled');
    }
}
