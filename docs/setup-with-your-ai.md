# Set up with your AI

Give your coding agent this prompt so it prepares a fresh Excubia install. You run `excubia:setup-link` yourself in your own terminal so the first-owner claim token never enters an AI transcript. Canonical install steps stay in [self-hosting](./self-hosting.md). MCP connection details stay in [mcp.md](./mcp.md).

## Copy this prompt

```text
Install and start Excubia App for me from https://github.com/qiick-io/excubia-app (develop or a release tag). Prefer Composer create-project when Packagist has the package; otherwise clone the repo.

Prerequisites: PHP 8.4, Composer 2, Node 24 / npm, SQLite (default) or MySQL 8 / PostgreSQL. HTTPS in production; local Herd/Flock is fine.

Fresh install only: use an empty target directory, or a create-project / clone that has never been migrated. If this tree already runs Excubia or has a customized `.env` I need to keep, stop and tell me to use `php artisan excubia:upgrade` instead. Never pass `--force` to `excubia:install` yourself (it rewrites `.env` from `.env.example` and can switch the database to SQLite).

Non-interactive prepare (stdin closed):
1. After create-project (or a clone that already copied `.env.example`), expect `.env` to exist with a generated APP_KEY. Edit that file so APP_URL and the database settings match the engine we chose (SQLite: create an empty database file first). Keep those same values for the options in step 2.
2. Run: php artisan excubia:install --no-interaction --no-npm --name=Excubia --url=<public-https-url> --db=<sqlite|pgsql|mysql|mariadb> (and the matching --db-host / --db-port / --db-database / --db-username / --db-password when not sqlite). Do not add `--force`. On a normal create-project tree the installer will abort because `.env` already exists (or if APP_ENV looks like production). That abort is expected — stop there. Tell me the exact directory, the URL and database options we intended, and that I must finish install in my own terminal (see “When the agent stops at install” below). Never invent a setup link.
3. If install somehow completed without aborting (rare: no `.env` yet), build assets if needed: npm ci && npm run build, then verify GET /health/live and GET /health/ready return 200, then stop and tell me to run `php artisan excubia:setup-link` myself.
4. Never use excubia:create-user or db:seed to create the first owner on a fresh instance. Never print, log or relay a `/setup#token=…` link.

Then help me register the first monitored Laravel project: I will create it in Excubia and keep the push token on my screen. Use the “Ask your AI” prompt from that dialog (it never includes the token). I paste EXCUBIA_APP_TOKEN myself. Confirm one report arrives on the project page without visiting Settings.
```

## When the agent stops at install

`composer create-project` always writes `.env` (from `.env.example` plus `APP_KEY`). With stdin closed, `excubia:install --no-interaction` without `--force` therefore always aborts and leaves that file untouched. That is intentional so an agent never rewrites your environment.

Finish in your own terminal (not through the agent):

1. From the install directory the agent reported, run interactive `php artisan excubia:install`, confirm overwriting the create-project `.env`, and answer name, public URL and database. Or, if you accept rewriting that file in one shot, run the same non-interactive command yourself with `--force` and the intended `--url` / `--db-*` options ([self-hosting](./self-hosting.md#with-composer-recommended)).
2. If you used `--no-npm`, run `npm ci && npm run build`.
3. Check `GET /health/live` and `GET /health/ready`.
4. Run `php artisan excubia:setup-link` yourself and open the printed `/setup#token=…` link in your browser within one hour. Never paste that link into the agent chat.

## What stays with you

| Secret or proof                          | Where it stays                                                                                                                                   |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| Setup link fragment (`#token=…`)         | Your terminal and browser only. You run `php artisan excubia:setup-link` yourself; the agent must never run that command or see the printed URL. |
| First owner password                     | Entered on `/setup` in the browser                                                                                                               |
| Project push token (`EXCUBIA_APP_TOKEN`) | Shown once in Excubia after project create/rotate; never in the AI prompt                                                                        |

## After install

1. On the server, run `php artisan excubia:setup-link` in your own terminal and open the printed link to create the organisation and owner ([first-run setup](https://github.com/qiick-io/app-ui/blob/develop/docs/auth.md#first-run-setup)).
2. Under **Projects**, create the first Laravel app. In the monitored project's `.env`, set `EXCUBIA_APP_URL` to the dashboard's base URL and `EXCUBIA_APP_TOKEN` to the push token. Copy **Ask your AI** for the non-secret steps.
3. In that project, run `php artisan excubia:push` once and open the project page in Excubia to confirm the report.
4. Optionally connect an MCP client ([mcp.md](./mcp.md)).

Agent-oriented index: [llms.txt](../llms.txt).
