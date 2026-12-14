# Set up with your AI

Give your coding agent this prompt so it prepares a fresh Excubia install. You run `excubia:setup-link` yourself in your own terminal so the first-owner claim token never enters an AI transcript. Canonical install steps stay in [self-hosting](./self-hosting.md). MCP connection details stay in [mcp.md](./mcp.md).

## Copy this prompt

```text
Install and start Excubia App for me from https://github.com/qiick-io/excubia-app (develop or a release tag). Prefer Composer create-project when Packagist has the package; otherwise clone the repo.

Prerequisites: PHP 8.4, Composer 2, Node 24 / npm, SQLite (default) or MySQL 8 / PostgreSQL. HTTPS in production; local Herd/Flock is fine.

Fresh install only: use an empty target directory, or a create-project / clone that has never been migrated. If this tree already runs Excubia or has a customized `.env` I need to keep, stop and tell me to use `php artisan excubia:upgrade` instead. Never pass `--force` to `excubia:install` on an existing install (it rewrites `.env` from `.env.example` and can switch the database to SQLite).

Non-interactive install (stdin closed):
1. Ensure `.env` has APP_KEY, APP_URL and the database settings for the engine we chose (SQLite: create an empty database file first). Keep those same values for the options in step 2.
2. Run: php artisan excubia:install --no-interaction --no-npm --name=Excubia --url=<public-https-url> --db=<sqlite|pgsql|mysql|mariadb> (and the matching --db-host / --db-port / --db-database / --db-username / --db-password when not sqlite). If the installer refuses because `.env` already exists or APP_ENV looks like production, stop and ask me — do not add `--force`.
3. Build assets if needed: npm ci && npm run build
4. Verify: GET /health/live and GET /health/ready return 200.
5. Stop. Tell me the install finished and that I must run `php artisan excubia:setup-link` in my own terminal (not through you), then open the printed `/setup#token=…` link in my browser within one hour to create the first owner. Never print, log or relay that link. Never use excubia:create-user or db:seed to create the first owner on a fresh instance.

Then help me register the first monitored Laravel project: I will create it in Excubia and keep the push token on my screen. Use the “Ask your AI” prompt from that dialog (it never includes the token). I paste EXCUBIA_APP_TOKEN myself. Confirm one report arrives on the project page without visiting Settings.
```

## What stays with you

| Secret or proof                          | Where it stays                                                                                                                                   |
| ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| Setup link fragment (`#token=…`)         | Your terminal and browser only. You run `php artisan excubia:setup-link` yourself; the agent must never run that command or see the printed URL. |
| First owner password                     | Entered on `/setup` in the browser                                                                                                               |
| Project push token (`EXCUBIA_APP_TOKEN`) | Shown once in Excubia after project create/rotate; never in the AI prompt                                                                        |

## After install

1. On the server, run `php artisan excubia:setup-link` in your own terminal and open the printed link to create the organisation and owner ([first-run setup](https://github.com/qiick-io/app-ui/blob/develop/docs/auth.md#first-run-setup)).
2. Under **Projects**, create the first Laravel app. Copy the push token into the monitored project's `.env`, and copy **Ask your AI** for the non-secret steps.
3. In that project, run `php artisan excubia:push` once and open the project page in Excubia to confirm the report.
4. Optionally connect an MCP client ([mcp.md](./mcp.md)).

Agent-oriented index: [llms.txt](../llms.txt).
