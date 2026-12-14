# Architecture Decision Records (ADRs)

This directory contains Architecture Decision Records for Excubia App, following the [Nygard/MADR-light format](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | Branch cleanup after merge | 2026-10-20 | Accepted |
| 0002 | qiick Excubia name and brand | 2026-10-30 | Accepted |
| 0003 | Foruli capsa in beech and Excubia refit (repo naming, Excubia parts) | 2026-10-31 | Accepted |
| 0004 | Excubia core and app split | 2026-11-01 | Accepted |
| 0005 | qiick auth contract (local users and optional SSO) | 2026-11-02 | Accepted |
| 0006 | qiick standards pack | 2026-11-08 | Accepted |
| 0007 | Vite+ as the qiick toolchain | 2026-11-09 | Accepted |
| 0008 | Dependabot alerts only | 2026-11-10 | Accepted |
| 0009 | GHCR packages are public | 2026-11-10 | Accepted |
| 0010 | Merge autonomy and branch protection | 2026-11-10 | Accepted |
| 0011 | Fleet core schema | 2026-11-19 | Accepted |
| 0012 | Roles, groups, initial admin and username | 2026-11-19 | Accepted |
| 0013 | Shared packages for API keys and outbound HTTP | 2026-11-19 | Accepted |
| 0014 | Core hardening | 2026-11-20 | Accepted |
| 0015 | Fleet contracts | 2026-11-20 | Accepted |
| 0016 | MCP OAuth stays Laravel-native | 2026-11-20 | Accepted |
| 0017 | Migrations freeze at first stable release | 2026-11-20 | Accepted |
| 0018 | Access package tables and Instituta teams | 2026-11-22 | Accepted |
| 0019 | Authorization package qiick/laravel-access | 2026-11-22 | Accepted |
| 0020 | LDAP lifecycle, identity tables and API key re-checks | 2026-11-22 | Accepted |
| 0021 | Answers on the mcp-oauth and access package designs | 2026-11-22 | Accepted |
| 0022 | MCP OAuth package and no identical code across products | 2026-11-22 | Accepted |
| 0023 | Package migrations before stable, and externa ships only stable packages | 2026-11-22 | Accepted |
| 0024 | Principal organisation is required in multi-tenant products | 2026-11-22 | Accepted |
| 0025 | Standard names in base packages | 2026-11-22 | Accepted |
| 0026 | Pre-1.0 extractions | 2026-11-23 | Accepted |
| 0027 | Fleet conventions | 2026-11-24 | Accepted |
| 0028 | Fleet erasure and CIMD | 2026-11-24 | Accepted |
| 0029 | qiick Companion design decisions (Excubia adopts first) | 2026-11-27 | Accepted |
| 0030 | Fleet standards F36–F46 and naming rules | 2026-11-29 | Accepted |
| 0031 | API and MCP write authorization | 2026-12-05 | Accepted |
| 0032 | App UI standards adopted | 2026-12-08 | Accepted |
| 0033 | Step-up confirmation standard | 2026-12-08 | Accepted |
| 0034 | Security and release standards decisions | 2026-12-10 | Accepted |
| 0035 | Step-up confirmation decisions | 2026-12-13 | Accepted |
| 0036 | Excubia OpenTelemetry ingest after 1.0 only | 2026-12-14 | Accepted |
| 0037 | Minor review findings fixed before each package 1.0.0 | 2026-12-14 | Accepted |

## Format

Each ADR follows the MADR-light structure:

```markdown
# NNNN Title

## Status
{Accepted | Superseded | Deprecated}

## Context
{What is the issue that we're seeing that is motivating this decision or change?}

## Decision
{What is the change that we're proposing or have agreed to implement?}

## Alternatives Considered
{What other options were considered? Why were they rejected?}

## Consequences
{What becomes easier or harder to do because of this change?}

## Links
{Public PRs, issues, docs, or related ADRs}
```

## How to Add a New ADR

1. Create a new file `NNNN-kebab-title.md` with the next sequential number
2. Follow the MADR-light format above
3. Add an entry to this index table
4. Link related ADRs in the Links section
5. Open a PR with title `docs(adr): add NNNN-kebab-title`

## Source

These ADRs were published from the private `LucaGiardi20/knowledge/decisions/` folder on 2026-12-14. Only decisions marked as publishable for Excubia App are included. See `adr-inventory-2026-12-14.md` for the full inventory.