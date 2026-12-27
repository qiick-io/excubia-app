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

- Migrations follow the qiick rule (decision 2026-11-20, which names Excubia) with a product exception (decision 2026-12-27, `docs/convention-exceptions.md`): production holds real data and is never reset, so migrations already on `develop` are never edited, renamed or deleted, before 1.0 too. A schema or stored-data change is a new migration with a safe backfill that applies with `php artisan migrate --force` to a database with data on SQLite, MySQL and PostgreSQL. `2026_11_24_105000`, `2026_12_02_100000`, `2026_12_14_190000` and `2026_12_23_080000` stay additive and are not folded into the `create_*` set. Recreate local databases with `migrate:fresh --seed`. The `migrations-frozen / migrations-frozen` check enforces the freeze only from the first stable tag, so review catches an in-place edit until then. See `docs/adoption-plan.md` for the history of package adoptions.
- Tests: no real network and no real CLI run: fake HTTP and `Process`.
- Privacy: no telemetry. Only package names and versions leave the server, through `qiick/excubia-core`. The AI assistant (#17) is off by default. Its tools, shared with the MCP server, are read tools and reversible write tools (#320: exception status, assignment, finding dismissal, alert mutes and maintenance windows, refresh report). Writes are on by default with no global switch (single tools turn off in Settings → AI → Tools), need the user's approval in the assistant and the tool’s resource write scope over MCP, and act with the user's own permissions. There are no destructive or security tools (deleting, tokens, users, roles, settings). Every tool call is logged (`ai` activity log, `surface: assistant|mcp`). A tool, read or write, never returns push tokens, user data or file paths (covered by a test). Tests fake the provider: no real AI call.
- Extra role suffixes (`App\Ai\Agents` → `Agent`, `App\Ai\Tools` → `Tool`) and the scaffolding the architecture test skips: `tests/Arch/naming-architecture.php`.
