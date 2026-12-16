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

With the package's consent and lifecycle protections, HTTPS consent stays in its initiating browser. Approval and administrator grant revocation use Fortify's factors or fresh MFA from the linked identity provider for SSO-only users. Excubia requests Signaculum's MFA authentication context and verifies the configured assurance claims of the signed ID token. The one-use proof is tied to the target, session and credential state and expires five minutes after authentication. Signing out everywhere, signing out other sessions after credential recovery or change, and administrator session revocation end independent OAuth access. The queue retries incomplete account and grant revocations and runs the installation-wide sweep. Connected apps shows pending revocations across browsers, 30 days of history and organisation-level oversight for administrators.

## Links

- Related: [0006 API and MCP write authorization](0006-api-mcp-write-authorization.md)
- Package work: [qiick-io/laravel-mcp-oauth](https://github.com/qiick-io/laravel-mcp-oauth)
- Package decision: [0009 Consent and grant lifecycle protections](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.3/docs/adr/0009-consent-and-grant-lifecycle-protections.md)
