# 0007 OpenTelemetry ingest only after 1.0

## Status

Accepted

## Date

2026-12-14

## Context

OTLP would let non-Laravel exporters send traces, metrics and logs into Excubia. The existing 1.x push contract is a typed, privacy-scrubbed JSON protocol. Building OTLP before the first stable release would expand scope, risk storing free-form attributes that break aggregate privacy, and compete with the 1.0 freeze work.

## Decision

Accept OpenTelemetry (OTLP) ingest only after the v1.0.0 schema freeze. Implementation adds new additive tables and routes; it does not modify frozen tables or the v1 push contract. Map selected signals into existing exception and runtime aggregates; do not redesign those stores for OTel, and do not retain raw spans as the default.

## Alternatives considered

- Build OTLP before 1.0: rejected; slips the stable release and pressures privacy and storage before the freeze.
- Never support OTLP: left open as a later product call; this decision only sequences ingest after 1.0 if built.
- Change push protocol v1 to carry OTel payloads: rejected; 1.x compatibility stays on the frozen JSON routes.

## Consequences

1.0 ships on the current core push contracts. A post-1.0 feature flag can expose OTLP routes with scrubbing and size limits. Compatibility docs keep protocol v1 separate from any later OTLP ingress.

## Links

- Related: [0003 Push protocol v1](0003-push-protocol-v1-aggregate-privacy.md), [0005 Schema freeze](0005-schema-freeze-at-first-stable.md)
- [docs/API.md](../API.md)
