<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/header-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset=".github/assets/header-light.svg">
    <img alt="Excubia: Self-hosted health dashboard built on Laravel" src=".github/assets/header-light.svg" width="100%">
  </picture>
</p>

# Excubia App

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/excubia-app/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/excubia-app)

PHPStan at `max` runs as an advisory check for PHP alongside the existing PHP quality gate. CodeQL covers GitHub Actions and JavaScript/TypeScript.

[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](./LICENSE)
[![GitHub release](https://img.shields.io/github/v/release/qiick-io/excubia-app?include_prereleases)](https://github.com/qiick-io/excubia-app/releases)

**Excubia App** is the open-source (MIT), self-hosted Laravel dashboard of [Excubia](https://github.com/qiick-io/excubia-core), part of the [qiick](https://qiick.io) suite. It keeps the health of all your Laravel projects in one place: PHP / Laravel / Node end of life, known vulnerabilities, abandoned, outdated and stale packages, licenses, next-major blockers and the suggested upgrade order, plus opt-in runtime monitoring, exceptions, scheduled tasks and alerts.

The checks run inside each project through [`qiick/excubia-core`](https://github.com/qiick-io/excubia-core), the Composer package with the `excubia` CLI and the checks engine. Each project pushes its reports to the app with its own token, so projects can live anywhere. The app stores them and shows them on one dashboard. It does not reimplement any check.

> **Status: beta.** Feature-complete for 1.0 and ready to try on real projects. See [CHANGELOG.md](./CHANGELOG.md). The ingest API and the core contracts are frozen; until 1.0.0 only fixes and additive changes land. Migrations can still change between betas, so upgrade one beta at a time and keep backups ([upgrades](./docs/self-hosting.md#upgrades)). Please [report issues](https://github.com/qiick-io/excubia-app/issues).

## Features

- **Reports:** worst severity per project, findings with fix hints, upgrade plan, report history, stale projects, license inventory.
- **Finding lifecycle:** first and last seen, fixed in which report, came back, per-finding history; dismiss a finding with a reason and an optional end date (the fields of an `excubia.json` ignore rule).
- **Runtime and exceptions (opt-in in each project):** requests, slow and N+1 queries, jobs, queue wait, cache, mail, outgoing HTTP, server metrics, with p50 / p95 / p99; masked exception groups.
- **Scheduled tasks:** late, missed and failed runs, "scheduler down".
- **Alerts** by mail and integrations, with mutes and maintenance windows, and a weekly digest.
- **Access:** users, groups, roles and permissions, two-factor and passkeys, optional OIDC single sign-on.
- **Self-hosted, no telemetry.** Excubia also watches its own install. Optional AI assistant with a local model, and an optional MCP server for clients such as Claude Code and Cursor ([docs/mcp.md](./docs/mcp.md)): they read your reports and, after your approval, resolve, assign, dismiss and mute (writes can be turned off).

## Quick start

**On a server (Composer):** Packagist does not publish `qiick/excubia-app` yet. Until it does, clone the repository or use Docker below. When Packagist has the package:

```bash
composer create-project --no-dev qiick/excubia-app my-excubia
cd my-excubia
nvm use   # Node 26
php artisan excubia:install
```

`create-project` only copies `.env` (if missing) and runs `key:generate`: no migrate, no seed, no SQLite assumption. `excubia:install` asks for the app name and URL and the database (SQLite, PostgreSQL, MySQL or MariaDB), writes `.env`, migrates, seeds the permissions and the system project, and builds the frontend. Then open `/setup` to create the admin and the first project. For CI, the same command runs without questions: `php artisan excubia:install -n --db=pgsql --db-host=… --url=https://…` (every answer has an option).

> **Install only, not the update channel.** `composer create-project` copies the app once. Once that tree is in **your** git remote, Composer does not pull newer Excubia releases into it. To stay current, track the Git tags (or add `upstream` and merge `vX.Y.Z`), then run `php artisan excubia:upgrade` (migrate, permissions, system project, caches, queue restart). Optional code sync, dry run first: `php artisan excubia:upgrade --sync-upstream=vX.Y.Z --dry-run`. Docker: pull a newer image tag. Details: **[docs/self-hosting.md](./docs/self-hosting.md#upgrades)**.

**With Docker:**

```bash
git clone https://github.com/qiick-io/excubia-app.git
cd excubia-app
docker compose up -d --build
```

Open <http://localhost:8080/setup>: create the admin, the first project, and copy the install snippet into that project. The compose file runs the web server, the queue worker and the scheduler, with SQLite in a volume. For production, put a TLS proxy in front and set `APP_URL` and `TRUSTED_PROXIES`.

Laravel Forge, Ploi or a plain server, HTTPS, backups and upgrades: **[docs/self-hosting.md](./docs/self-hosting.md)**. Which excubia-core version each feature needs: **[docs/compatibility.md](./docs/compatibility.md)**.

All pages: **[docs/README.md](./docs/README.md)**. See the [ASVS 5.0 Level 2 security assessment](docs/asvs.md) and [WCAG 2.2 AA verification](docs/accessibility.md).

## Add a project

1. In the app, open **Projects → New project** (or the last step of `/setup`) and give it a name. The app shows the push token **once**: copy it.
2. In the Laravel project to watch, install the core package (1.0.0-beta.1 or later, the first version with `excubia push`):

    ```bash
    composer require qiick/excubia-core:^1.0@rc
    ```

3. Add the two lines from the token dialog to the project's `.env`:

    ```dotenv
    EXCUBIA_APP_URL=https://excubia.example.com
    EXCUBIA_APP_TOKEN=excubia_…
    ```

    Set both variables in every environment that runs the push, including CI and the Laravel scheduler. With `EXCUBIA_APP_TOKEN` set, Excubia Core requires the URL from `EXCUBIA_APP_URL` even if `app.url` is set in `excubia.json`.

4. Schedule the push in the project's `routes/console.php`, and keep that project's scheduler running too:

    ```php
    use Illuminate\Support\Facades\Schedule;

    Schedule::command('excubia:push')->daily();
    ```

Run `php artisan excubia:push` once to send the first report. A project that has not reported for 36 hours (setting in **Settings → Project**) shows as stale. Lost the token? Use **New push token** on the project row. **Revoke** stops pushes until you issue a new one. For the project side (CI pushes, `--strict`, exit codes), see [`qiick/excubia-core`](https://github.com/qiick-io/excubia-core#readme).

**Runtime and exceptions (optional).** With `runtime.enabled` or `exceptions.enabled` in the project's `excubia.json`, `excubia:push-runtime` runs every minute and sends per-minute aggregates (requests per route, slow queries, jobs, scheduled tasks, outgoing HTTP per host) to `/api/v1/runtime` and masked exception groups to `/api/v1/exceptions`, with the same URL and token. The core masks everything before it leaves the project; no request bodies, headers, users, IP addresses or query bindings are sent.

**Scheduled tasks (optional).** `excubia:push` sends the project's schedule with each report, and the runtime `scheduledTask` aggregates carry the same `taskId`. The **Schedule** tab of the project lists each task with its last run, next due time and status: late (no run within `lateAfterMinutes`, default 5, after the due time), missed (still no run at the next due time), failed, or skipped. Tasks limited to other environments (the `environment` the project reports, from excubia-core 1.0.0-beta.4; with an older core, read from the project's exceptions) and, in maintenance mode, tasks without `evenInMaintenanceMode()` are not expected to run. When `excubia:heartbeat` stops too, the tasks show "Scheduler down" and one `schedule.scheduler_down` alert is sent instead of one per task. Missed and failed runs send `schedule.missed` and `schedule.failed` alerts, except when runs are sampled (`sampleRate` below 1), where a missing run proves little.

**Route names and off-by-default types.** A request is shown under its route name; a route without a name is shown under its URI template and method (`POST /mcp/{server}`), never the URL, an id or a query string. The `cache`, `commands` and `queueWait` types are off by default in excubia-core, so their cards stay empty until the project's `excubia.json` turns them on: `"runtime": {"cache": {"enabled": true, "sampleRate": 0.1}, "commands": {"enabled": true}, "queueWait": {"enabled": true}}`. `cache` adds a listener to every cache event of every store (the database store included), so sample busy apps; `queueWait` adds a timestamp to every queued job payload; `commands` records one entry per Artisan command run. The runtime summary of the MCP server and the assistant adds `cache.hint` when the range holds no cache events, as the cache type may be off. Costs: [excubia-core runtime monitoring](https://github.com/qiick-io/excubia-core/blob/develop/docs/guides/runtime-monitoring.md).

**Live health (optional).** With `runtime.health.enabled` in the project's `excubia.json` (qiick/excubia-core 1.0.0-beta.3 and later), `excubia:push-runtime` sends one `health` sample per check and server each minute. The project overview then shows a **Live health** card (per check, per server, last sample time, refreshed every minute), and three alerts follow it: `health.failed` when a server's last two readings of a check fail (a `skipped` sample is no reading), sent again when the set of failing findings changes; `health.recovered` when no server's latest reading fails any more; and `health.stale` when a server that was sending stops for five minutes. The alerts ignore a stale server, but when every server is stale nothing recovers: silence is never a recovery. An `infrastructure.failed` of a report and a `health.failed` for the same check and finding within 15 minutes send one alert; the other is kept in the history as a duplicate. The dashboard's project list shows each project's live health too. Mutes and maintenance windows apply. Projects without health samples keep the daily report only.

**Alert channels.** Alerts go out through the queue, to the signed webhook, Slack, Telegram and email. Each channel has its own minimum severity, events and projects in **Settings → Integrations**, where project settings managers also change the default severity of each event (the `can-manage-project-settings` permission). Users turn alert emails on for themselves in **Settings → Profile**, with their own filters, for the projects they can see; the same filters drive the in-app notifications (the bell in the sidebar), which are on by default from High severity and kept 30 days. The alerts one report raises go out as one Slack, Telegram and email message per channel (the webhook still gets one request per alert), and the same event, project and subject alerts at most once an hour unless it gets worse (`EXCUBIA_ALERT_THROTTLE_MINUTES`). `eol.approaching` (90, 30 and 7 days before the security support of PHP, Laravel or Node ends, `EXCUBIA_EOL_ALERT_DAYS`) and `eol.reached` alert once per threshold and runtime cycle. See [Alerts](./docs/self-hosting.md#alerts) for the events, the webhook payload and signature.

**Alert controls.** The **Alerts** tab of a project lists every alert: sent, failed delivery, suppressed (with the reason) or skipped (no channel takes it). From a row, mute the rule (the event on this project) or the issue (one finding, task, cache store…) for 1 hour, 24 hours, 7 days or forever. Maintenance windows, one-off or weekly in a timezone, suppress the project's alerts while in force, and so does the core `laravel-maintenance-mode` finding of the latest report (schedule alerts excepted: the Schedule tab already pauses the tasks that do not run in maintenance mode). `project.token_changed` is only silenced by an explicit mute, and never throttled.

## Account security

See [identity confirmation](./docs/identity-confirmation.md) for Security, Sessions, and passkey recovery. Operators upgrading an existing deployment can check [the upgrade notes](./UPGRADING.md).

## Privacy

- Projects send their reports only to this app, authenticated by their own token.
- The checks run inside each project, through `qiick/excubia-core`. They send only package names and versions to public data sources.
- The app itself calls nothing outside your server except the mail server, the OIDC provider and the AI provider you configure, and the public data sources of `qiick/excubia-core` (Packagist, OSV, endoflife.date, GitHub) for the system project's daily check. Those receive package names and versions only. Disable the system project to stop them.
- No telemetry and no third-party trackers.
- The AI assistant is off by default. When you turn it on, it sends to the AI provider you configure:
    - the questions users ask;
    - the data its tools read: project names, findings, package names and versions, upgrade steps, exception groups, runtime tables, scheduled tasks, active alert mutes and maintenance windows (with the name a user gave the window).

    It never sends push tokens, user data or file paths. With the default local model (Ollama), nothing leaves your network.

- The MCP server accepts OAuth tokens and personal API keys. Both are scoped to the user's access. Instance administrators can turn off OAuth under Settings → Integrations. Excubia never calls the client.

## Stack

PHP 8.4, Laravel 13, Inertia, React 19, TypeScript, Tailwind CSS v4, Pest, Pint, Larastan — the same stack as [Externa](https://github.com/qiick-io/externa-core).

## Contributing

Open or pick an issue first; one issue per pull request, branches from `develop`, Conventional Commits. See [`CONTRIBUTING.md`](./CONTRIBUTING.md).

### Local development

```bash
git clone https://github.com/qiick-io/excubia-app.git && cd excubia-app
composer install && npm ci
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
composer run dev
```

Open the link from `php artisan excubia:setup-link` (`/setup#token=…`) to create the first owner. Agent-oriented steps: [docs/setup-with-your-ai.md](docs/setup-with-your-ai.md). In `local` and `testing` only, `php artisan db:seed` may create `INITIAL_SUPER_ADMIN_EMAIL` when `INITIAL_SUPER_ADMIN_PASSWORD` is set, is not `password` (any case) and passes the password policy; elsewhere it skips and points at the setup link. `excubia:create-user` refuses a fresh instance and uses the same password validation for later accounts.

### Checks

CI (`.github/workflows/ci.yml`) runs on every pull request and push to `develop` and `main`:

- **PHP 8.4** and **PHP 8.5**: `npm run build`, Pint, PHPStan, Pest, `npm run lint` and `npm run types`. Run the same locally before a push (see `CLAUDE.md`).
- **Core contract (^1.0@beta)** and **Core contract (dev-develop)**: the end-to-end test between `qiick/excubia-core` and this app.
- **Docker image** (`.github/workflows/docker.yml`): builds the production image and checks that a fresh container answers `/up` and `/setup`. On a release tag it also publishes the image to GHCR, after `signed-tag / verified` confirms the maintainer's signature. CI pulls base images through mirror.gcr.io.
- **Dependency audit** (`.github/workflows/audit.yml`): `composer audit` and `npm audit` (production packages, high and critical), also every night.
- **Accessibility**: the axe smoke test (`tests/Browser/A11ySmokeBrowserTest.php`) on login, the first-run wizard, dashboard, projects, a project overview, runtime, exceptions and settings, in light and dark plus one high-contrast pass. It fails on any serious or critical violation. Pull requests to `develop` run only this smoke test; pushes and pull requests to `main` run every test in `tests/Browser`.

The contract test serves this app with `php artisan serve` on a throwaway SQLite database, registers a project with a push token, and creates a throwaway Laravel app that installs `qiick/excubia-core` with every runtime type and exception capture turned on. It sends some traffic to that app, then runs `excubia:check --format=json`, `excubia:push` and `excubia:push-runtime` against this app. It fails unless every command succeeds (the push commands fail on any non-2xx answer) and the app stored a report, runtime aggregates and an exception group. Runtime entries of a type this app does not know yet are reported as a warning. Run it locally after `composer install`:

```bash
scripts/e2e/core-contract.sh               # latest tag (^1.0@beta)
scripts/e2e/core-contract.sh dev-develop   # excubia-core develop
```

It needs PHP 8.4+ with `pdo_sqlite`, Composer and curl, and uses ports 8765 and 8766 (`E2E_APP_PORT`, `E2E_PROBE_PORT`). Your `.env` and database are not touched; `E2E_KEEP=1` keeps the work directory with the logs.

Browser tests (Pest browser plugin with Playwright) are not part of `php artisan test`. Run them locally after `npm run build`:

```bash
npx playwright install chromium   # once
vendor/bin/pest tests/Browser
```

## License

[MIT](./LICENSE)
