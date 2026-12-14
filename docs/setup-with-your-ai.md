# Set up with your AI

Give your coding agent this prompt so it installs Excubia, hands you the one-time setup link, and never invents the first owner's password. Canonical install steps stay in [self-hosting](./self-hosting.md). MCP connection details stay in [mcp.md](./mcp.md).

## Copy this prompt

```text
Install and start Excubia App for me from https://github.com/qiick-io/excubia-app (develop or a release tag). Prefer Composer create-project when Packagist has the package; otherwise clone the repo.

Prerequisites: PHP 8.4, Composer 2, Node 24 / npm, SQLite (default) or MySQL 8 / PostgreSQL. HTTPS in production; local Herd/Flock is fine.

Non-interactive install (stdin closed):
1. Ensure `.env` has APP_KEY, APP_URL and database settings (SQLite: create an empty database file first).
2. Run: php artisan excubia:install --no-interaction --force --no-npm --name=Excubia --url=<public-https-url>
3. Build assets if needed: npm ci && npm run build
4. Run: php artisan excubia:setup-link
5. Print only the resulting /setup#token=… URL to me. Do not put the token in logs, shared transcripts or git. I open that link in my browser within one hour to create the first owner. Never use excubia:create-user or db:seed to create the first owner on a fresh instance.

Verify: GET /health/live and GET /health/ready return 200. After I claim the setup link, I can sign in.

Then help me register the first monitored Laravel project: I will create it in Excubia and keep the push token on my screen. Use the “Ask your AI” prompt from that dialog (it never includes the token). I paste EXCUBIA_APP_TOKEN myself. Confirm one report arrives on the project page without visiting Settings.
```

## What stays with you

| Secret or proof | Where it stays |
| --- | --- |
| Setup link fragment (`#token=…`) | Operator browser only; issued by `php artisan excubia:setup-link` |
| First owner password | Entered on `/setup` in the browser |
| Project push token (`EXCUBIA_APP_TOKEN`) | Shown once in Excubia after project create/rotate; never in the AI prompt |

## After install

1. Open the printed setup link and create the organisation and owner ([first-run setup](https://github.com/qiick-io/app-ui/blob/develop/docs/auth.md#first-run-setup)).
2. Under **Projects**, create the first Laravel app. Copy the push token into the monitored project's `.env`, and copy **Ask your AI** for the non-secret steps.
3. In that project, run `php artisan excubia:push` once and open the project page in Excubia to confirm the report.
4. Optionally connect an MCP client ([mcp.md](./mcp.md)).

Agent-oriented index: [llms.txt](../llms.txt).
