# MCP server

Use the UUID strings returned by the tools when referring to reports, exception groups and
alert mutes and maintenance windows. The report comparison tool takes report UUIDs, exception writes take group
UUIDs, and `unmute-alert` takes the mute and maintenance window UUIDs returned by `list-alert-mutes`
and `mute-alert`.

Excubia serves the Model Context Protocol over streamable HTTP at `{APP_URL}/mcp`.
HTTP failures carry a stable `error` code and a `message` in JSON. MCP protocol failures retain their JSON-RPC `error` object, including its numeric code.

Clients can sign in with OAuth or present a personal API key. Each tool checks
the credential's selected scope, the owner's current permissions and project access.
No server-side AI provider is required.

## Connect with OAuth

OAuth is enabled by default. In **Settings → Integrations → AI clients**, copy the
MCP URL from an administrator account. Use the same HTTPS URL in your client.

- **Claude.ai**: in **Customize → Connectors**, add a custom connector and paste the URL.
  If prompted for a registration method, select **Automatic registration (DCR)**.
- **ChatGPT**: in **Plugins → Add custom MCP server**, paste the URL and select OAuth.
- **Claude Code**: run `claude mcp add --transport http excubia https://excubia.example.com/mcp`,
  then open `/mcp` to sign in.

On the consent screen, select the tool scopes you want to share. In Settings →
Connected apps you can review or revoke each of your connections.

The audited **Allow AI clients to connect with OAuth** switch is on by default.
While off, it blocks new authorizations and already-issued OAuth tokens. Unexpired
tokens can resume when it is on again. API keys work in either state.

Before upgrading a deployment that set `EXCUBIA_MCP_ENABLED=false` or
`MCP_OAUTH_ENABLED=false`, keep those variables set and run `php artisan excubia:upgrade --force`.
The upgrade saves each opt-out into Settings → Integrations and audits it. Remove the retired
variables (`MCP_OAUTH_ENABLED`, `MCP_OAUTH_CIMD_ENABLED`,
`MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER`) before the next ordinary boot — with them
still set the app refuses to start. To keep the entire MCP endpoint unreachable, block `/mcp`
at the deployment's ingress.

Run `php artisan mcp-oauth:check` after migrating. The package generates an
encrypted signing key ring in the shared application database when a key pair
has not been provisioned. Replicas use the same database and APP_KEY. Read the
[package's upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/develop/UPGRADING.md)
before rotating an application or signing key.

On MySQL, run migrations with a database role that can create the OAuth client
ownership trigger when binary logging is active. The deployment check verifies
that the trigger was installed. See the [MySQL trigger requirements](https://dev.mysql.com/doc/refman/8.0/en/create-trigger.html).

On a new install, clients can register only after the first administrator account exists.
Until then `POST /oauth/register` answers 404.

## Create an API key

1. Sign in to Excubia and open **Settings → API keys**.
2. Click **Create API key**, name it after the client (for example "Claude Code on my laptop"),
   and choose **Read** or **Write** for each resource the client needs. Write includes Read
   for that resource. The live summary shows what the key may do with your current permissions.
   Set an expiry. To change scopes later, create a new key and revoke the old one.
3. Copy the key (`exc_live_…` or `exc_test_…`). It is shown once; Excubia stores only a hash of it.

Your account must hold `can-use-ai` and `can-show-projects`. The available write scopes also
require the respective project's management permission. The picker shows which levels you can grant.

The key uses your assigned permissions within the organisation where it was issued. MCP selects
that organisation from the verified key. To see projects over MCP, you also need `can-show-projects`
from a role such as Reader or Admin. Revoke the key on the same page when you no longer use it.
Deactivating or deleting your account revokes all your keys and connected apps at once; if the account is activated again,
create a new key. Creating, revoking and the first use of a key are in the
activity log, and so is every MCP tool call (`ai` log, event "AI tool", with `surface: mcp`, the
tool, the arguments and the outcome).

Keep the key out of shared files: put it in an environment variable or your client's secret store,
not in a config file you commit.

## Connect a client

The examples use `https://excubia.example.com/mcp` and a key in the environment variable
`EXCUBIA_API_KEY`. Replace the URL with your Excubia URL.

### Claude Code

```bash
claude mcp add --transport http excubia https://excubia.example.com/mcp \
  --header "Authorization: Bearer $EXCUBIA_API_KEY"
```

Add `--scope user` to use it in every project. `claude mcp list` shows whether it connected.

### Cursor

In `~/.cursor/mcp.json` (every project) or `.cursor/mcp.json` (one project):

```json
{
    "mcpServers": {
        "excubia": {
            "url": "https://excubia.example.com/mcp",
            "headers": {
                "Authorization": "Bearer ${env:EXCUBIA_API_KEY}"
            }
        }
    }
}
```

### Claude Desktop

Use a custom connector to connect Claude Desktop with OAuth. For an API key, use the
[`mcp-remote`](https://www.npmjs.com/package/mcp-remote) bridge (it needs Node.js) in
`claude_desktop_config.json` (Settings → Developer → Edit Config):

```json
{
    "mcpServers": {
        "excubia": {
            "command": "npx",
            "args": [
                "-y",
                "mcp-remote",
                "https://excubia.example.com/mcp",
                "--header",
                "Authorization:${EXCUBIA_AUTH}"
            ],
            "env": {
                "EXCUBIA_AUTH": "Bearer exc_live_your_key"
            }
        }
    }
}
```

The header has no space after the colon because some clients split arguments on spaces; the
space sits inside the `EXCUBIA_AUTH` value. Restart Claude Desktop after saving.

### Other clients

Any client that speaks MCP over streamable HTTP works: point it at the `/mcp` URL and send the
header `Authorization: Bearer <key>`. To try the server by hand, run
`php artisan mcp:inspector mcp` on the Excubia host and add the same header.

## Tools

The tools are the AI assistant's, so both answer the same way. **Settings → AI → Tools** turns a
tool off for both. `tools/list` returns every tool in one page.

### Read tools

Each read tool is listed only when the key grants its resource scope. They carry
`readOnlyHint` and `idempotentHint`.

| Scope                                         | Tools                                                                                                                                                                  |
| --------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `projects:read`                               | `list-projects`. The optional latest report summary also needs `reports:read`.                                                                                         |
| `reports:read`                                | `get-report-history`, `get-upgrade-plan`.                                                                                                                              |
| `reports:read` and `findings:read`            | `get-latest-report`, `compare-reports`.                                                                                                                                |
| `findings:read`                               | `search-findings`.                                                                                                                                                     |
| `exceptions:read`                             | `list-exception-groups`.                                                                                                                                               |
| `runtime:read`                                | `get-runtime-summary`, `get-schedule-status`.                                                                                                                          |
| `alerts:write` or `maintenance-windows:write` | `list-alert-mutes`, for the target the scope covers. There is no read scope for alerts: only someone who can end a mute or window (`can-manage-alerts`) can list them. |

| Tool                    | What it returns                                                                                                                                                                                                                                                                                                  |
| ----------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `list-projects`         | Up to 25 visible projects in name order, with slug, enabled, stale, last report and the latest report summary. Pass the returned `nextAfter` value as `after` to continue.                                                                                                                                       |
| `search-findings`       | Findings that warn or fail, filtered by project, severity, package, advisory, check or dates. Checks up to 100 projects and 250 reports. Narrow the project or dates if `isTruncated` is true.                                                                                                                   |
| `get-latest-report`     | One project's latest report: up to 100 findings per call, their total, and skipped checks.                                                                                                                                                                                                                       |
| `compare-reports`       | What is new and what was resolved between two reports of a project (the latest two by default).                                                                                                                                                                                                                  |
| `get-report-history`    | The report summaries of a project, newest first.                                                                                                                                                                                                                                                                 |
| `get-upgrade-plan`      | The suggested upgrade steps of a project.                                                                                                                                                                                                                                                                        |
| `list-exception-groups` | A project's exception groups seen in a time range (1h to 14d): class, message, where, counts, releases, status.                                                                                                                                                                                                  |
| `get-runtime-summary`   | A project's runtime over a time range: requests with percentiles, slowest routes, slow queries, jobs, and more.                                                                                                                                                                                                  |
| `get-schedule-status`   | A project's scheduled tasks: status, last and next due time, last run and the runs per outcome.                                                                                                                                                                                                                  |
| `list-alert-mutes`      | A project's active alert mutes (`target: rule`), or its open and coming maintenance windows (`target: maintenance_window`), whoever set them up, with the ids `unmute-alert` takes, 100 a call: pass `nextCursor` back as `cursor` until it is null. It never says who set one up, only whether a mute is yours. |

`get-latest-report` returns at most 100 findings, or about 100 KB of them, with the total in
`findingCount`. While `nextOffset` is not null, call it again with that `offset`. `compare-reports`
has the same limits for each list, gives the totals in `newCount` and `resolvedCount`, and sets
`isTruncated`. Texts longer than 2,000 characters are cut in both.

`search-findings` gives each finding its `fingerprint`, which the finding write tools take;
`list-exception-groups` gives each group its `id`.

### Write tools

Listed for keys with the corresponding resource write scope; there is no global write switch.
Only a creator whose role allows that write can grant the scope, and choosing it grants consent
for those writes. The client asks before each call. Tools that handle several resources check
the scope for the chosen target:

- `exceptions:write` updates exception status and assigns exception groups.
- `findings:write` dismisses, restores and assigns findings.
- `alerts:write` mutes and unmutes alert rules.
- `maintenance-windows:write` opens and closes maintenance windows.
- `reports:write` refreshes the system project report.

Each tool runs the same action as the button in the UI, with your permissions on a project you can
see: a reader without `can-manage-exceptions` cannot resolve an exception over MCP either.

| Tool                      | What it does                                                                                                                                                  | Needs                   |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------- |
| `update-exception-status` | Resolve, ignore or reopen exception groups of one project, by id (at most 200).                                                                               | `can-manage-exceptions` |
| `assign-items`            | Assign exception groups (by id) or findings (by fingerprint) to `me`, to a user by email who can see the project, or to `nobody`.                             | the list's permission   |
| `dismiss-finding`         | Dismiss a finding with a kind and reason, with an optional last day (a snooze).                                                                               | `can-dismiss-findings`  |
| `restore-finding`         | Remove a finding's dismissal or snooze.                                                                                                                       | `can-dismiss-findings`  |
| `mute-alert`              | Mute one alert event of a project for 1h, 24h, 7d or forever (`target: rule`), or open a one-off or weekly maintenance window (`target: maintenance_window`). | `can-manage-alerts`     |
| `unmute-alert`            | End one mute by its id or every mute of an alert event, or close a maintenance window by its id, also when someone else opened it.                            | `can-manage-alerts`     |
| `refresh-report`          | Queue a new report of the Excubia system project ("Refresh now"). Other projects push their own reports.                                                      | `can-run-checks`        |

`dismiss-finding` requires `project`, `fingerprint`, `reason` and `kind`. Set `kind` to
`accepted_risk`, `false_positive` or `fixed_elsewhere`. The optional `until` is the last day of
the snooze, inclusive, in `YYYY-MM-DD` format. A later report resurfaces a dismissed finding
if its severity increases or its affected package, version or other structured details change.

`unmute-alert` is off by default. An administrator can enable it in **Settings → AI → Tools**.
Its MCP annotation asks clients to confirm each call because ending a mute or maintenance window
removes the record. In the assistant, both `mute-alert` and `unmute-alert` require approval each time.

### Turn the write tools off

- **Settings → AI → Tools**: untick single tools, for the assistant and MCP.
- Give the client only the read scopes it needs.

Clear the config cache after changing `.env` (`php artisan config:clear`, or `excubia:upgrade`).

### What the tools never return

Push tokens, API keys, user data (names, emails, assignees), stack frames or other file paths,
server host names, and the deprecation sources, from a read or a write tool. This is covered by a
test for both the assistant and the MCP server.

## Limits and errors

- `401`: the key is missing, unknown, revoked or expired, or its owner is deactivated.
- `403`: the key has no usable resource scope. A tool whose resource scope is missing is hidden and cannot be called.
- `404`: MCP is turned off, or OAuth is off and the request targets an OAuth route.
- `403 request_not_allowed`: the key's request restrictions refuse this request.
- `429`: more than 20 failed attempts per minute from one IP (`API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`;
  then even a correct key gets 429 until the window ends), or more than
  `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` requests per minute with one key. The `Retry-After`
  and `X-RateLimit-*` headers say when to try again. With an OAuth access token the `429` body is
  `{"error":"temporarily_unavailable"}` and it carries `Retry-After`, `RateLimit-Policy` and
  `RateLimit` (draft-ietf-httpapi-ratelimit-headers-12), for example
  `RateLimit-Policy: "excubia-mcp-oauth";q=60;w=60` and `RateLimit: "excubia-mcp-oauth";a=0;w=42`.

Behind a reverse proxy, set `TRUSTED_PROXIES` so the failed-attempt limit counts the client's IP,
not the proxy's.
