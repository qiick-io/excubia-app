<?php

declare(strict_types=1);

/**
 * Excubia's MCP server (#234), streamable HTTP at `POST /mcp`, as externa-core's.
 *
 * Enabled by default. Clients authenticate with an OAuth bearer token or a personal API key.
 * Each tool checks its own resource scope.
 * Outside the `web` group:
 * no session and no CSRF, so a signed-in browser cannot drive the tools. The API key
 * middleware limits failed attempts per IP and requests per key.
 */

use App\Http\Controllers\PreviewMcpOAuthConsentController;
use App\Http\Middleware\AuthenticateMcpMiddleware;
use App\Http\Middleware\EnsureMcpEnabledMiddleware;
use App\Http\Middleware\EnsureSetupIsCompleteMiddleware;
use App\Mcp\Servers\ExcubiaServer;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Qiick\McpOAuth\McpOAuthRoutes;

Mcp::web('/mcp', ExcubiaServer::class)
    // qiick/laravel-api-keys answers 401s with the RFC 6750 challenge (no error code when no
    // credentials were sent); Laravel MCP's own header would overwrite it with invalid_token.
    ->withoutMiddleware(AddWwwAuthenticateHeader::class)
    ->middleware([
        EnsureMcpEnabledMiddleware::class,
        AuthenticateMcpMiddleware::class,
    ])
    ->name('mcp');

McpOAuthRoutes::register(PreviewMcpOAuthConsentController::class);

// The package has no option for this. firstOrFail: a renamed route must not reopen registration.
collect(Route::getRoutes()->getRoutes())
    ->firstOrFail(fn (RegisteredRoute $route): bool => $route->getName() === 'mcp-oauth.register')
    ->middleware(EnsureSetupIsCompleteMiddleware::class);
