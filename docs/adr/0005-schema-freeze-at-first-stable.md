# 0005 Schema freeze at first stable release

## Status

Accepted, amended on 2026-12-27 (see Amendment).

## Date

2026-11-20

## Context

Excubia App is not yet at a stable 1.0.0 tag. Treating every beta migration as frozen forced additive `alter_` migrations for schema that could still be corrected in place, and produced install failures when a restored frozen `create_` disagreed with a later fix.

## Decision

Migrations freeze at the first stable release (`v1.0.0` without a pre-release suffix). Until then, schema changes edit the relevant `create_` migrations and local databases are recreated. Before 1.0, fold beta `add_` / `alter_` / `drop_` migrations into the `create_` set so stable ships one migration per table. After 1.0, migrations are forward-only. Beta release notes state that an upgrade may require recreating the database.

## Alternatives considered

- Freeze migrations from the first beta tag: rejected; disposable betas should not accumulate irreversible schema history.
- Allow editing released stable migrations: rejected; operators need additive upgrades after 1.0.

## Consequences

Pre-1.0 dogfood databases may be wiped on schema change. Post-1.0 features such as OpenTelemetry ingest must be additive (see [0007](0007-opentelemetry-ingest-after-1-0.md)).

## Amendment (2026-12-27)

The production installation holds real data and is never reset, so from 2026-12-27 migrations are never edited in place, before 1.0 too. The four migrations `2026_11_24_105000`, `2026_12_02_100000`, `2026_12_14_190000` and `2026_12_23_080000` stay additive and are not folded into the `create_` set. Folding them would need a production reset, so that alternative was rejected. Local databases stay disposable. The exception is written down in [docs/convention-exceptions.md](../convention-exceptions.md) and in `qiick-standards.json` (C34). It ends at the first stable tag, when the fleet freeze covers the same ground. Instituta has the same exception for the same reason.

## Links

- Product guidance: [docs/agents](../agents)
- [Convention exceptions](../convention-exceptions.md)
