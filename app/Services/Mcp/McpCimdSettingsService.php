<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use Illuminate\Database\QueryException;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentSwitchContract;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\SettingTypeMismatchException;

/** Reads the instance switch on the primary through the settings package. */
final readonly class McpCimdSettingsService implements ClientMetadataDocumentSwitchContract
{
    public const string KEY = 'mcp_oauth_cimd_enabled';

    public function __construct(private SettingsContract $settings) {}

    public function isEnabled(): bool
    {
        try {
            return $this->settings->bool(self::KEY);
        } catch (QueryException|SettingTypeMismatchException) {
            return false;
        }
    }
}
