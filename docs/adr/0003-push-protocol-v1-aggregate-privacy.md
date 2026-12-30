# 0003 Push protocol v1 with aggregate privacy

## Status

Accepted. The endpoint paths are amended by [0014](0014-push-api-under-v1.md): the push API lives under `/api/v1`, and the paths below are deprecated aliases until 2.0.

## Date

2026-11-02

## Context

Monitored projects must send health reports, runtime aggregates and masked exceptions to Excubia App without turning the dashboard into a raw log or PII sink. The trust boundary is the project push token, not a personal API key.

## Decision

Freeze push protocol version 1 for the whole 1.x line on three JSON endpoints: `POST /api/reports`, `/api/runtime` and `/api/exceptions`. Authenticate with a per-project bearer token stored only as a hash. Require HTTPS (except loopback), `protocolVersion` 1, and idempotent `batchId` handling. Default capability `privacyLevel` is `aggregate`: no URLs, IP addresses, headers or payloads in stored telemetry; exception messages and frames are masked in the core before they leave the project. Personal API keys authenticate MCP and REST only, never push ingest.

## Alternatives considered

- Accept personal API keys for push: rejected; wrong trust boundary and broader blast radius on leak.
- Store raw request or exception payloads by default: rejected; conflicts with aggregate privacy and retention goals.
- Leave the protocol unversioned: rejected; 1.x clients and apps need a frozen contract.

## Consequences

`excubia-core` 1.x and Excubia App 1.x stay compatible on these routes. Breaking ingest changes need a new protocol version. Security and API docs describe validation, limits and retention against this model.

## Links

- [docs/API.md](../API.md)
- [docs/SECURITY-MODEL.md](../SECURITY-MODEL.md)
- Core contracts: [excubia-core `docs/CONTRACTS.md`](https://github.com/qiick-io/excubia-core/blob/develop/docs/CONTRACTS.md)
