# Architecture Decision Records

Product-specific decisions for Excubia App. Fleet-wide decisions (schema, packages, tooling, shared standards) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| #    | Title                                             | Date       | Status   |
| ---- | ------------------------------------------------- | ---------- | -------- |
| 0001 | Product name Excubia and Watch-fire mark          | 2026-10-30 | Accepted |
| 0002 | Split into `excubia-core` and `excubia-app`       | 2026-11-01 | Accepted |
| 0003 | Push protocol v1 with aggregate privacy           | 2026-11-02 | Accepted |
| 0004 | MCP OAuth stays Laravel-native                    | 2026-11-20 | Accepted |
| 0005 | Schema freeze at first stable release             | 2026-11-20 | Accepted |
| 0006 | API and MCP write authorization by resource scope | 2026-12-05 | Accepted |
| 0007 | OpenTelemetry ingest only after 1.0               | 2026-12-14 | Accepted |
| 0008 | Laravel Boost fleet agent tooling standard        | 2026-12-16 | Accepted |
| 0009 | Step-up blocked recovery footer                   | 2026-12-16 | Accepted |
| 0010 | Adopt shared Passkeys security section            | 2026-12-16 | Accepted |
| 0011 | Project group and project navigation              | 2026-12-16 | Accepted |
| 0012 | Adopt admin UI interaction rules                  | 2026-12-16 | Accepted |
| 0013 | Internally scrolling card tables sticky header    | 2026-12-16 | Accepted |
| 0014 | Push API under `/api/v1` with deprecated aliases  | 2026-12-27 | Accepted |

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
