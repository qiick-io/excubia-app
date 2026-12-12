<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Mcp\McpCimdSettingsService;
use App\Services\Mcp\McpOAuthAuditService;
use App\Services\Mcp\McpOAuthConsentService;
use App\Services\Mcp\McpOAuthCredentialService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\Mcp\McpOAuthSettingsService;
use Illuminate\Support\ServiceProvider;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentSwitchContract;
use Qiick\McpOAuth\Contracts\ConsentProviderContract;
use Qiick\McpOAuth\Contracts\GrantAuthorizerContract;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Contracts\McpCredentialBinderContract;

final class ExcubiaMcpOAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(McpOAuthGrantService::class);
        $this->app->alias(McpOAuthGrantService::class, GrantCeilingContract::class);
        $this->app->alias(McpOAuthGrantService::class, GrantStoreContract::class);
        $this->app->bind(ConsentProviderContract::class, McpOAuthConsentService::class);
        $this->app->bind(ApiKeyAuthenticatorContract::class, McpOAuthCredentialService::class);
        $this->app->bind(GrantAuthorizerContract::class, McpOAuthCredentialService::class);
        $this->app->bind(McpCredentialBinderContract::class, McpOAuthCredentialService::class);
        $this->app->bind(AdminSwitchContract::class, McpOAuthSettingsService::class);
        $this->app->bind(ClientMetadataDocumentSwitchContract::class, McpCimdSettingsService::class);
        $this->app->bind(AuditLoggerContract::class, McpOAuthAuditService::class);
    }
}
