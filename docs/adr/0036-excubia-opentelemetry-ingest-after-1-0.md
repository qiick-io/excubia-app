# 0036 Excubia OpenTelemetry Ingest After 1.0 Only

## Status
Accepted

## Context
Excubia will accept OpenTelemetry (OTLP) ingest. The schema freeze rule (excubia-app develop, docs/agents/excubia-product.md) allows only forward migrations after 1.0.

## Decision
Excubia will accept OpenTelemetry (OTLP) ingest only after the v1.0.0 schema freeze. The implementation adds new additive tables and routes; it does not modify existing frozen tables or the v1 push contract.

## Reason
Building OTLP ingest before 1.0 would slip the stable release, risk privacy/model mismatches (OTel attributes carry URLs, user IDs, query text), and exhaust the 1 GB Cloud MySQL budget if raw spans are retained. The feasibility study (docs/excubia-otel-feasibility.md) recommends additive after 1.0 (Option B).

## Alternatives Considered
- Build before 1.0: rejected as it would slip the stable release, risk privacy/model mismatches, and exhaust Cloud MySQL budget
- Rely on external cron or webhook pings to wake the app: rejected as it adds operational complexity and a point of failure outside Laravel Cloud's managed platform

## Consequences
- OTLP ingest is purely additive: new tables (`otel_batches`, optional short raw buffer) and new routes (`/v1/traces`, `/v1/metrics`, `/v1/logs`) mapping into existing exception and runtime aggregates
- Schema freeze respected: no modifications to existing frozen tables or v1 push contract
- Feasibility study documented in `docs/excubia-otel-feasibility.md`

## Links
- Related: 0004 Excubia Core and App Split
- Related: Excubia OTLP Feasibility