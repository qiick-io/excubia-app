# Excubia product rules

Read before changing the product scope, checks integration, migrations, tests, privacy, AI or MCP tools, or architecture.

Excubia App is the optional, open-source (MIT), self-hosted Laravel dashboard of Excubia (qiick suite). It registers Laravel projects, runs the checks of the Composer package `qiick/excubia-core` against them, stores the reports, and shows them on a multi-project dashboard. Later (Phase B) it also receives opt-in runtime monitoring from projects that install `qiick/excubia-core`, and it will be offered on qiick Cloud.

- **The checks engine lives in `qiick/excubia-core`.** Never reimplement or copy a check, parser, data-source client or renderer here. If the core lacks an API the app needs, stop and ask the maintainer about changing `qiick-io/excubia-core`.
- Scope is defined by the issues of the current milestone. Issues labelled `needs-decision` are not approved: do not build them.
- **Keep it small.** Use less code and fewer moving parts. No feature, package, service or abstraction that an issue does not ask for.
- Display name in the UI is "Excubia", never "qiick Excubia".

## Stack (aligned with `qiick-io/externa-core`)

- PHP 8.4, Laravel 13, official Laravel React starter kit as generated: Inertia 3, React 19, TypeScript, Tailwind CSS v4, Fortify auth, Wayfinder.
- Node 24 (`.nvmrc`), Vite+ (`vp`). SQLite by default for self-hosting; database driver via `.env`.
- Dev: Pest 5 (+ pest-plugin-laravel), Pint (laravel preset), Larastan, `vp check` (lint and format).

## Implementation rules

- Migrations follow the qiick rule (decision 2026-11-20, which names Excubia). Until the first stable `v1.0.0` tag, edit the table's `create_*` migration for a schema change. Recreate local databases with `migrate:fresh --seed`. Only the maintainer recreates production. Fold `add_*` / `alter_*` migrations into the `create_*` ones before 1.0. After the first stable tag, migrations are forward-only and must apply with `php artisan migrate --force` to a customer database with data on SQLite, MySQL and PostgreSQL. The `migrations-frozen / migrations-frozen` check passes until a stable tag exists. See `docs/adoption-plan.md` for package adoptions and their database resets.
- Tests: no real network and no real CLI run: fake HTTP and `Process`.
- Privacy: no telemetry. Only package names and versions leave the server, through `qiick/excubia-core`. The AI assistant (#17) is off by default. Its tools, shared with the MCP server, are read tools and reversible write tools (#320: exception status, assignment, finding dismissal, alert mutes and maintenance windows, refresh report). Writes are on by default and switchable off (`EXCUBIA_AI_WRITE_ENABLED`, `EXCUBIA_MCP_WRITE_ENABLED`, Settings → AI → Tools), need the user's approval in the assistant and the tool’s resource write scope over MCP, and act with the user's own permissions. There are no destructive or security tools (deleting, tokens, users, roles, settings). Every tool call is logged (`ai` activity log, `surface: assistant|mcp`). A tool, read or write, never returns push tokens, user data or file paths (covered by a test). Tests fake the provider: no real AI call.
- Extra role suffixes (`App\Ai\Agents` → `Agent`, `App\Ai\Tools` → `Tool`) and the scaffolding the architecture test skips: `tests/Arch/naming-architecture.php`.
