# 0004 MCP OAuth stays Laravel-native

## Status

Accepted

## Date

2026-11-20

## Context

Excubia App exposes MCP tools over HTTP. Remote connectors expect OAuth. Externa proved a Passport + `laravel/mcp` pattern where each product is its own authorization server. A central MCP token issuer would force every self-hosted Excubia install to run a second service.

## Decision

Excubia adopts the same Option A pattern: this app is the OAuth authorization server for its own `/mcp`, using Passport and `laravel/mcp` as shipped. Consent narrows the grant to Excubia projects and the same resource scopes API keys use. Sign-in for people stays Fortify (and optional OIDC); Passport does not replace that. Shared code moves to a package only when a second product needs it.

## Alternatives considered

- Central MCP authorization server: rejected for self-hosted single-product installs and dual token paths.
- API keys only for MCP: rejected; major remote connectors require OAuth.

## Consequences

Install and upgrade must provision Passport keys before OAuth can be enabled. MCP and REST share one entitlement model. Third-party OAuth clients build on the same server.

## Links

- Related: [0006 API and MCP write authorization](0006-api-mcp-write-authorization.md)
- Package work: [qiick-io/laravel-mcp-oauth](https://github.com/qiick-io/laravel-mcp-oauth)
