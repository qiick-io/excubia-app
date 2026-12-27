# 0014 Push API under `/api/v1` with deprecated aliases

## Status

Accepted. Amends the endpoint paths of [0003](0003-push-protocol-v1-aggregate-privacy.md).

## Date

2026-12-27

## Context

[0003](0003-push-protocol-v1-aggregate-privacy.md) froze push protocol version 1 on `POST /api/reports`, `/api/runtime` and `/api/exceptions`. The body carries `protocolVersion`, so the path had no version, and the app wrote an F27 divergence for it. The fleet rule F27 puts every public API under a version prefix and retires a version only with `Deprecation` and `Sunset` headers and a major release. Excubia 1.0 is the last moment to move the paths without a breaking change: clients of a self-hosted app upgrade on the operator's schedule.

## Decision

Before 1.0 the push API moves to `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions`, and the OpenAPI document to `/api/v1/openapi.json`. The unversioned paths stay as deprecated aliases until Excubia 2.0: the same handlers, token, body limit, validation and rate limit. Every alias answer carries `Deprecation: @1798329600` (RFC 9745, 2026-12-27), `Link: <…/docs/API.md#deprecated-unversioned-paths>; rel="deprecation"` and `Link: </api/v1/…>; rel="successor-version"` (RFC 5829), from `SetDeprecationHeadersMiddleware` of laravel-http-basics. `Sunset` (RFC 8594) is added at least six months before 2.0, when its date is known. Protocol version 1, the bodies and the status codes do not change.

## Alternatives considered

- Keep the unversioned paths with a permanent F27 exception: rejected; every other fleet API is versioned in its path, and an exception that never ends hides the difference instead of closing it.
- Move the paths and drop the old ones in 1.0: rejected; every excubia-core 1.x pre-release pushes to the unversioned paths and would break on upgrade.

## Consequences

The F27 divergence is removed: the conventions check passes with the versioned routes. The OpenAPI document lists the aliases as deprecated operations until 2.0. A newer excubia-core pushes to `/api/v1`; older cores keep working through 1.x and see the `Deprecation` header. The rejection counters on Settings → System count both paths under the same endpoint name.

## Links

- [docs/API.md](../API.md#deprecated-unversioned-paths)
- [docs/compatibility.md](../compatibility.md)
- Fleet decision: `knowledge/decisions/2026-12-27-excubia-push-api-v1`
