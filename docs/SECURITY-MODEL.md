# Security model of Excubia App

This document describes what Excubia App receives, where it stores it, how long it keeps it, and who can see it. It is the threat model of the security review (#51) and is kept up to date with every change to a data flow. The checks engine, the collectors and their scrubbing live in `qiick/excubia-core`; see its own `docs/SECURITY-MODEL.md`.

The [OWASP ASVS 5.0 Level 2 assessment](asvs.md) is the product security checklist. It links each requirement to evidence and open gaps.

## Trust boundaries

| Actor                                      | Trusted for                                                        | Not trusted for                                                                                |
| ------------------------------------------ | ------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------- |
| Operator (whoever runs the container)      | `.env`, `APP_KEY`, the database, the reverse proxy                 | —                                                                                              |
| Super-admin                                | every permission, roles, project settings, integrations, SSO       | —                                                                                              |
| Admin                                      | projects, users, groups, findings, exceptions, admin-only projects | roles, permissions, jobs, System page, project settings (not granted by default); super-admins |
| Reader and custom roles                    | only the permissions their roles grant                             | projects restricted to admins, any write they were not granted                                 |
| Monitored project (push token)             | pushing reports, runtime and exceptions **for its own project**    | every string it sends: package names, messages, URLs, task and route names are untrusted input |
| Identity provider (OIDC)                   | the `sub` and a verified `email` of the users it signs in          | anything else in its claims                                                                    |
| Alert receivers (webhook, Slack, Telegram) | receiving alert payloads                                           | Excubia never follows their redirects nor reads more than the status code                      |
| AI provider (off by default)               | answering questions over the tool results, proposing write calls   | tool results contain project text: the agent is told to treat it as data (prompt injection)    |

## Data flows

### 1. Push tokens

- **Created** when a project is created or its token is rotated: `excubia_` + 40 random characters (`Str::random`, CSPRNG, about 238 bits).
- **Stored** only as `sha256` in `projects.push_token_hash` (hidden from serialization and excluded from the activity log). The plain token is flashed once to the creator's session (`pushToken` flash from the Projects flow) and never stored or logged.
- **Checked** by `AuthenticateProjectTokenMiddleware`: the bearer token is hashed and looked up by hash. The comparison is an indexed equality on a hash of a high-entropy secret, so it leaks no usable timing. Disabled projects get 403, unknown or revoked tokens 401.
- **Rotated or revoked** by users who may edit the project (`ProjectPolicy::manageToken`); the system project has no token. Both are written to the activity log and raise a `project.token_changed` alert, without the token.
- **Rate limit** (`excubia-push`): `EXCUBIA_PUSH_REQUESTS_PER_MINUTE` per project, or per client IP for a missing or unknown token, so made-up tokens do not each get their own bucket.

### 2. Ingest (`POST /api/reports`, `/api/runtime`, `/api/exceptions`)

- **Received**: JSON envelopes of protocol version 1 (`batchId` UUID v4, `sentAt`, and `report`, `runtime` or `exceptions`). Bodies over `EXCUBIA_PUSH_MAX_KILOBYTES` (1024 KB) get 413; PHP's `post_max_size` caps it first in the Docker image (16 MB). JSON is decoded by Laravel with PHP's default depth limit (512).
- **Validated** per field in `StorePushedReportRequest`, `StorePushedRuntimeRequest` (one rule set per known runtime type: dimensions are enums, patterns or strings of at most 2000 characters, metrics are typed numbers) and `StorePushedExceptionsRequest` (class 255, message 1000, at most 50 frames, 5 previous classes). Unknown runtime types are skipped and counted (`projects.skipped_runtime_aggregates`), never stored.
- **Stored** with explicit column mapping (no mass assignment from the payload): `health_reports.report` (the report JSON as sent, except `evidenceUrl` values that are not `http(s)` and an `environment` that does not match `^[A-Za-z0-9_-]{1,64}$`, which are dropped), `projects.environment` (the last valid `environment` of a report or runtime batch), `findings` and `finding_events` (lifecycle), `scheduled_tasks` and `scheduled_task_runs`, `runtime_aggregates` and `runtime_hourly_rollups`, `exception_groups` and `exception_occurrences`. Exception messages and frames are masked by excubia-core before they leave the project (emails, IPs, tokens, hosts, numbers); the app stores what it receives.
- **Idempotent**: a repeated `batchId` stores nothing (`health_reports.batch_id`, `pushed_batches` unique per project and type), also under a concurrent retry.
- **Rejections** (4xx) are counted per hour in `ingest_rejections` (endpoint, status, reason: `token`, `disabled`, `too_large`, `throttled` or the first invalid field path). No body, token or IP is kept. Token rejections (401, 403) are also counted in the cache for the `push.rejected` alert: per project, or per client under a SHA-256 of the IP that expires after the hour; the alert carries the reason, count and endpoint, never the IP or the token.
- **AI usage** (`ai`, `aiTool`, #129): operation, provider, model, agent and tool class names, counts, durations and token, audio and search-unit usage. excubia-core never sends prompts, instructions, attachments, messages, responses, reasoning, tool arguments or results, conversation ids or users, and the AI tab says so. Costs are computed in the app from the price table (Settings → AI prices, `can-manage-alerts`); monthly budgets per project need `can-manage-alerts` on a visible project.
- **Octane workers** (`octane`, #168): server name or hashed id, Octane server and worker type names, counts, request counts at worker stop and memory in MiB. excubia-core never sends URLs, routes, request, response or task data, worker ids, PIDs or exception messages.
- **Reverb servers** (`reverb`, #175): server name or hashed id, the Reverb app id (or a hash of it), counts of messages, connections and channels by name prefix, and the peak of connections. The `laravel-reverb` check sends only whether the server answered and the connect time. excubia-core never sends message payloads, event or channel names, socket ids, origins, app keys, secrets, hosts or ports.
- **Billing webhooks** (`billingWebhook`, #178): the provider name, the provider's event type, counts and durations. excubia-core never sends anything else of a webhook payload: no amounts, currencies, customer or subscription ids, emails, cards or metadata. The `laravel-cashier` check sends booleans only, never a key, secret or prefix.
- **Authentication** (`auth`, #180): the auth guard name and counts of logins, failed logins, lockouts and Sanctum token authentications. excubia-core never sends usernames, emails, user ids, credentials, tokens or IP addresses. The `laravel-api-tokens` check sends counts, minutes and booleans only, never a token, token name or ability, user id, key, path or domain.
- **Search (Scout)** (`scout`, #184): the searchable model class, the `scout.driver` name, the operation (`index`, `remove`, `search`), counts, the number of records an index job carried and job durations. excubia-core never sends search queries, record ids or keys, or record data.
- **Feature flags (Pennant)** (`pennant`, #189): the feature name (or, for a name with other characters, the first 12 hex characters of its sha256) and counts of active and inactive checks, first resolutions and checks of an undefined feature. excubia-core never sends the scope (user, team or other model) or the flag's value.
- **Strings are untrusted**: React escapes every string it renders; no page uses `dangerouslySetInnerHTML` on pushed data (the only uses are the 2FA QR SVG from Fortify and the paginator labels Laravel builds). Links built from pushed data are limited to `http(s)` evidence URLs. The weekly digest escapes Markdown in pushed strings (`Markdown::withSecuredEncoding`).

### 3. Projects, reports and telemetry on the pages

- **Who sees it**: users with `can-show-projects`, for projects whose visibility is "everyone"; projects restricted to admins are visible only to the `admin` and `super-admin` roles. Every project page, tab, partial reload and action is authorized against `ProjectPolicy`, and every child record (finding, exception group, alert mute, maintenance window, alert) is checked against the project in the URL. `tests/Feature/Security/RouteAuthorizationTest.php` walks every named route as a reader and as a non-admin user with every permission against an admin-only project.
- **Writes**: dismissing findings needs `can-dismiss-findings`, changing exception status `can-manage-exceptions`, alert mutes and maintenance windows `can-edit-projects`, refreshing the system report `can-run-checks`; all also need to see the project.
- **Fleet, dashboard, digest and assistant** read only `Project::visibleTo($user)`.
- **Install-wide pages** (System, Activity log, Jobs) are behind their own permissions, granted only to super-admins by default. Their per-project rows follow the same visibility (#152): System lists pushes, skipped runtime types and failed alert deliveries only for `Project::visibleTo($viewer)`; the Activity log hides entries about projects the viewer cannot see, and entries about deleted projects from non-admins (their visibility can no longer be checked); the Jobs page shows job classes, queues and the first 500 characters of the exception, never the payload, and alert delivery errors name only the channel. Install-wide counters (queue backlog, failed jobs, push rejections) stay install-wide. `RouteAuthorizationTest` checks that a non-admin holding every permission sees no admin-only project name on these pages.

### 4. Retention

| Data                                                             | Kept                                                                      | Setting                                                                    |
| ---------------------------------------------------------------- | ------------------------------------------------------------------------- | -------------------------------------------------------------------------- |
| Health reports                                                   | the latest N per project (default 30)                                     | `EXCUBIA_REPORTS_KEPT_PER_PROJECT`, Settings                               |
| Findings and finding events                                      | while the project exists (resolved findings stay as history)              | —                                                                          |
| Runtime aggregates, hourly rollups, task runs                    | 14 days; runtime minutes older than 48 hours are folded into hours (#212) | `EXCUBIA_RUNTIME_RETENTION_DAYS`, Settings; `EXCUBIA_RUNTIME_MINUTE_HOURS` |
| Daily AI usage per provider and model (#129)                     | the longer of the runtime retention and 62 days (budget and digest)       | `EXCUBIA_RUNTIME_RETENTION_DAYS`, Settings                                 |
| Exception groups (totals, first and last seen, releases)         | 90 days after last seen                                                   | `EXCUBIA_EXCEPTIONS_RETENTION_DAYS`, Settings                              |
| Exception occurrences                                            | 14 days; minutes older than 48 hours are folded into hours (#214)         | `EXCUBIA_EXCEPTION_OCCURRENCE_DAYS`; `EXCUBIA_RUNTIME_MINUTE_HOURS`        |
| Pushed batch ids                                                 | 14 days                                                                   | —                                                                          |
| Alert history                                                    | the longer of the two retentions above                                    | —                                                                          |
| Ended alert mutes                                                | deleted daily                                                             | —                                                                          |
| Ingest rejection counters                                        | 2 days                                                                    | —                                                                          |
| Activity log (incl. IP and user agent, failed login identifiers) | 365 days (security logs 730), and always the newest 10,000 per log        | Settings → General → Activity log retention                                |
| Assistant conversations                                          | until the user deletes them, or the user is deleted                       | —                                                                          |
| Sessions, failed jobs, cache                                     | Laravel defaults (`SESSION_LIFETIME`, `queue:prune-failed` not scheduled) | —                                                                          |

Deleting a project deletes its reports, findings, telemetry, tasks, alerts, mutes and windows (foreign keys cascade).

### 5. Users, sign-in and the first run

- **Passwords** are hashed with Argon2id (`qiick/laravel-access`; a legacy bcrypt hash moves to Argon2id at the next sign-in), with the password policy of Settings → Security; login is throttled per email and IP; 2FA (TOTP, recovery codes encrypted with `APP_KEY`) and passkeys come from Fortify and Laravel Passkeys, and 2FA can be required for everyone. Inactive users are signed out (`EnsureUserIsActiveMiddleware`).
- **Roles: you can only grant what you hold** (#151, `RoleGrantService`). Super-admins grant anything. Anyone else may grant a permission they hold, and a role whose permissions they all hold, with two exceptions: `super-admin` is granted only by super-admins and `admin` only by holders of the `admin` role, because both carry more than their permissions (super-admin passes every check, admin sees projects restricted to admins). This applies to the roles of a user (`can-create-users`, `can-edit-users`), the roles of a group (`can-*-groups`) and the permissions of a custom role (`can-*-roles`; built-in roles stay read-only). Enforced in `StoreUserRequest`, `UpdateUserRequest`, `UserGroupRequest` and `RoleRequest`; the user and group drawers offer only grantable roles.
- **Taking away is granting too**: a user, group or custom role that holds a role or permission the actor could not grant is "above" the actor, and `UserPolicy`, `UserGroupPolicy` and `RolePolicy` refuse to edit, reset the password of, or delete it. So nobody strips a stronger user, and nobody takes over one by setting its email or password. A consequence: a custom role that manages users also needs the permissions of the roles its holders should manage (for example `can-show-projects` to manage readers).
- **Your own access**: only a super-admin may change their own roles, join or leave a group that carries roles, or change the roles of a group they belong to (validation errors on `roles` and `users`; the role picker is locked in the UI). The last active super-admin cannot be removed.
- `tests/Feature/Security/RoleEscalationTest.php` covers custom roles holding `can-edit-users`, `can-edit-groups` and `can-edit-roles` on every user, group and role endpoint.
- **First run (`/setup`)**: the admin step exists only while the `users` table is empty. Creation runs under a cache lock and re-checks the table inside it, so two concurrent submissions create one super-admin; the request is throttled (6 per minute). The operator runs `php artisan excubia:setup-link` and uses the one-time setup URL. Its token expires after one hour. Once any user exists, GET `/setup` always renders the closed page; first projects are created under the normal Projects flow, not under `/setup`.
- **OIDC** (`qiick/laravel-oidc`, #356): the authorization code flow with PKCE (`S256`), `state` and `nonce`; the `id_token` is validated (signature from the JWKS, `iss`, `aud`, `exp`, `nonce`) and userinfo claims never override its `amr`, `acr` or `sid`. The provider is read from Settings → Application only, never from `OIDC_*` env vars; `auth/oidc/redirect`, `callback` and `backchannel-logout` answer 404 while SSO is off or incomplete. Redirect and callback are throttled (10 per minute per IP). Discovery, token, userinfo and JWKS URLs must not resolve to private or metadata addresses (unless `oidc.http.allow_private_hosts` is true in config for a lab IdP). A user is found by the identity (issuer + `sub`) in `user_identities`, never by email; an existing account is linked by verified email only with **auto-link** on, an unknown email gets a `reader` only with **JIT** on, inactive users are refused. An SSO login runs Excubia's TOTP challenge when 2FA is required or the user turned TOTP on, unless the signed `id_token` proves MFA (`amr: mfa`). A back-channel logout from the IdP ends the matching Excubia sessions on their next request. **SSO-only mode** hides the password form; only active super-admins with TOTP or a passkey still sign in locally (`/login?local=1`), and the mode is inert while SSO is off, so an unreachable IdP never locks the owner out. The client secret is encrypted with `APP_KEY`.

#### Context-specific password words

NIST SP 800-63B-4 §3.1.1.2 asks the verifier to refuse passwords built from context-specific words: the service's name and the account's own identifiers. `qiick/laravel-access` does this for every new local password (`ContextSpecificPasswordRule` in the package's `PasswordPolicyService` rule). Excubia supplies these words:

| Source                   | Words                                                                                                                        |
| ------------------------ | ---------------------------------------------------------------------------------------------------------------------------- |
| Product and vendor       | `excubia`, `qiick` (`config/access.php` `passwords.context_words`)                                                           |
| Application Name         | the current `app_name` setting (`APP_NAME` as its default), passed at runtime by `SettingsRepositoryService::passwordRule()` |
| The account's own values | email local part, name and username, each whole and in parts                                                                 |

The account words come from the account whose password is set, never from the signed-in admin: a reset uses the account the broker resolved, administrator create and edit, setup, `excubia:create-user` and the seeder use the new account's values (`User::passwordOwner()` with `PasswordPolicyService::forAccount()` or `validatedHash()`). Self-service changes use the signed-in user.

The package compares the whole password: after Unicode normalisation and case folding, a password is refused when its letters spell exactly one of the words, with any separators, digits or symbols around or inside it and common substitutions such as `0` for `o` and `@` for `a`. A passphrase that only contains a word, such as `Excubia2026!harbour`, is accepted. Words under four letters are skipped. There is no operator-defined list: product words are config, not environment settings.

#### Password policy and breach lookup

The rule is the shared NIST SP 800-63B-4 policy of `qiick/laravel-access`: 15 to 128 characters, counted in characters, no composition rules, and the package's local blocklist of common passwords, plus the context-specific words above. Strong is the only policy offered: NIST allows a shorter minimum only when every password sign-in also challenges a second factor, and Excubia's does not (Fortify challenges a confirmed TOTP only, so a passkey-only or unenrolled user signs in with the password alone). The rule applies to every new password: setup, reset, change, administrator create and edit, `excubia:create-user` and the seeder. Writers outside a form request hash through `PasswordPolicyService::validatedHash()`.

**Check new passwords against Have I Been Pwned** (Settings → Authentication & security) is a separate setting, off by default. When it is on, new passwords are checked with a padded HTTPS range request to `api.pwnedpasswords.com`. Excubia sends the first five hexadecimal characters of a SHA-1 digest and checks the returned suffixes locally, with redirects disabled and a three-second connection and request timeout. An unavailable provider produces a warning with the HTTP status when available and allows the password if local checks pass. [Have I Been Pwned API documentation](https://haveibeenpwned.com/API/v3#PwnedPasswords).

#### Concurrent browser sessions

Excubia sets no per-account limit on concurrent browser sessions. Signing in from another browser opens an independent session and leaves existing sessions active. Each session has its own inactivity timer, which defaults to 120 minutes via `SESSION_LIFETIME` in `config/session.php`.

Verify the policy by signing in to the same account from two separate browser profiles. Open the dashboard in both, sign out of the first, then reload the dashboard in the second. The first profile returns to sign-in and the second still opens the dashboard. `ConcurrentSessionsBrowserTest` exercises this with the default database session driver.

#### Absolute browser session lifetime

`config/session.php` caps each browser session at 24 hours from sign-in. The cap limits how long a continuous dashboard session can be used and follows the overall reauthentication interval recommended for AAL2. The configurable inactivity timeout measures time between requests. [NIST SP 800-63B reauthentication](https://pages.nist.gov/800-63-4/sp800-63b/aal/#reauthentication-1).

`EnforceAbsoluteSessionLifetimeMiddleware` invalidates the session at the cap, including during continued activity. A user who selects Remember me can resume after the inactivity timeout until the original deadline. For SSO sign-ins, Excubia requests `max_age` equal to the absolute lifetime in seconds. The OIDC package validates the signed `auth_time` with 60 seconds of clock leeway, so a recent IdP session can support silent sign-in. The package requires `auth_time` when the authorization request asked for a maximum age. Browser sessions and remember cookies issued before this control require a fresh sign-in on their next use.

#### Signing out other browsers after a factor change

Excubia offers to end other browser sign-ins after a password change or recovery, a confirmed change to two-factor authentication, a recovery-code regeneration, or adding or removing a passkey. The offer is available for five minutes in the browser that completed the change. In password recovery it appears on the sign-in page, and the reset also rotates Laravel's remember token. SSO credentials are managed by the identity provider.

Keeping the other sessions clears the offer. Revoking them records the account and the number of ended sessions in the `auth` activity log.

The registry checks local sign-ins even when Laravel regenerates the session ID or restores a remembered browser. The registry UUID in the session and the encrypted remember cookie must refer to an active record for the account. Sign-ins issued before registry enforcement require a fresh sign-in on their next use. This action affects Excubia browser sign-ins. Personal API keys and sessions at the identity provider have their own lifecycle.

#### Administrative browser session termination

From Users, an administrator can sign out every browser for an account they may edit. A super-admin can also end all registered browser sessions, including their own. Confirming either action records the actor, scope and number of signed-out browsers in the `auth` activity log. Users can sign in again while their accounts remain active.

#### Viewing and ending your own browser sessions

Settings → Browser sessions shows active sign-ins for the current account. To end one or all of them, including the current browser, confirm a password or passkey through Fortify, or confirm at the configured identity provider. The SSO flow requests fresh authentication and verifies that the signed issuer and subject belong to the current account. Confirmation lasts five minutes and applies only in the browser that completed it.

Ending sessions from Settings records the acting account and the number of revoked sessions in the `auth` activity log.

#### Sensitive project and audit actions

Deleting a project requires identity confirmation and its exact name. Changing general instance settings, including data retention, or changing AI model or tool settings requires confirmation for that submission. Exporting the activity log requires a confirmation from the past five minutes.

Only admins may manage accounts that belong to a user group with project grants or change membership in, delete, or restore those user groups. Deleting a project group that backs any of those grants also requires admin authority. Activity listing and export apply project visibility to finding and exception entries. New assignment and exception-status events retain the project reference after the item is pruned.

### 6. Alerts, digest and outbound requests

- **Settings** (Settings → Integrations, `can-manage-project-settings`): the webhook signing secret, the Slack incoming-webhook URL and the Telegram bot token are encrypted with `APP_KEY`. The settings page shows an issued signing secret once so the operator can configure the receiver. Later visits show presence flags for these credentials. The activity log records the update without secret values. The alert webhook destination URL and Telegram chat id are shown.
- **Payload**: event id and type, severity, project name and slug, time, a link to the project, and event data (counts, subjects such as a package name or task name). Never tokens, report bodies, exception messages or user data.
- **Webhook signature** (`qiick/laravel-outbound` Standard Webhooks): `webhook-id`, `webhook-timestamp` and `webhook-signature: v1,<base64>` over `<id>.<timestamp>.<raw body>` with a `whsec_` secret. Envelope `{type, timestamp, data}`; the delivery id is header-only. Receivers should compare in constant time, reject skewed timestamps and deduplicate by `webhook-id`. Both keys sign during the rotation grace period. [Secrets runbook](runbooks/secrets.md#runtime-credentials).
- **HTTPS-only outbound:** `OUTBOUND_HTTPS_ONLY` defaults to true and cannot be set to false in production (boot fails). Slack URLs are SSRF-checked at save like the alert webhook URL.
- **SSRF**: every delivery must be HTTPS without credentials in the URL; every IPv4 and IPv6 address of the host must be public (loopback, private, link-local, reserved and IPv4-mapped ranges are refused, as are hosts that do not resolve), the request connects to the address that was checked (`CURLOPT_CONNECT_TO` via `PinnedHttpClient`, no DNS rebinding), redirects are not followed, timeouts are 3 s to connect and 5 s in total. Slack URLs must start with `https://hooks.slack.com/`; Telegram goes to `api.telegram.org` only.
- **Errors**: a failed delivery records only the channel, the HTTP status or the exception class. URLs (which carry the Slack secret or the Telegram token) never reach `failed_jobs`, the logs, the Jobs page or Settings.
- **Alert emails** go to active, verified users who turned them on in their profile, only for projects they can see (checked when the alert is raised), with the same payload as the other channels. Markdown in pushed strings is escaped.
- **In-app notifications** follow the same rule (active users who can see the project when the alert is raised). The notification endpoints only read and change the signed-in user's own rows.
- **Weekly digest** emails go to users who opted in, with only the projects they can see: names, counts, package names, exception classes and their route or job (never the message), task names.

### 7. AI assistant (off by default)

- The assistant is off by default (instance setting `ai_enabled`, changed only in Settings → AI → Models by `can-manage-project-settings` and recorded as `settings_updated`): no page, no route that answers, no outbound call. When on, users need `can-use-ai`.
- Read tools run as the asking user (`Project::visibleTo`): project names and slugs, report summaries, findings (package, version, message, fix hint, advisory id), upgrade steps, exception groups (class, masked message, where, counts; no stack frames), runtime tables (routes, queries, jobs, hosts called; no server names or deprecation sources) and scheduled tasks. Each is narrowed to an allowlist of fields. Never push tokens, user data or file paths (covered by `tests/Feature/Assistant/AssistantToolsTest.php`).
- Write tools (#320, on by default, no global switch: decision 2026-12-05, writes follow approval and resource scopes; Settings → AI → Tools turns single tools off) are reversible only: exception status, assignment, finding dismissal, alert mutes and maintenance windows, refresh of the system report. Each runs the Action of the UI after the same ProjectPolicy check on a project the user can see (`manageExceptions`, `manageFindings`, `manageAlerts`, `refreshReport`), validates its arguments, and returns no user data (an assignee is given by email but never echoed; an unknown email and a user who cannot see the project get the same error). There are no destructive or security tools. In the assistant every write call pauses the turn until the user approves it (laravel/ai approvals); "always" skips the question for those tools in that conversation only, and is dropped with the conversation.
- What leaves the server: the user's questions and those tool results, to the provider in `config/ai.php` (Ollama on the same network by default). The system prompt tells the model that tool results are data, not instructions; answers are rendered as plain text, so an injected instruction can at most change the wording of an answer, not run code or tools with more rights.
- **Project text reaching other agents (#476).** In the in-app assistant every write waits for the user's approval. Elsewhere Excubia does not control the agent: an MCP client holding a resource write scope decides about approvals itself, and a copied fix prompt runs in the developer's coding agent. So every MCP tool result starts with a `notice` that its strings come from the monitored projects and are data, the server instructions say the same, and copied fix prompts put the project's text (messages, hints, class names, stack frames) in a fenced block labelled as reported data, never as the task or as Excubia's own advice. Pushed values in the prompt's own sentences (check and package names, versions) are cut to one line of at most 300 characters, and evidence links must be valid https URLs. This lowers the risk; it cannot stop an agent that follows injected text anyway, and tool results still carry the projects' own strings (that is their purpose), so grant resource write scopes only to clients that ask before acting.
- Conversations are stored in `agent_conversations` and `agent_conversation_messages`, scoped to their owner (reading, continuing and deleting are all checked).

### 7a. Personal API keys

- **Created** by each user for themselves in Settings → API keys (#315), with a name, grantable scopes and an optional expiry date. Choosing **Read** grants the resource’s read scope. Choosing **Write** grants its write scope and includes Read. To change scopes, create a new key and revoke the old one.
- **Issued and verified** by `qiick/laravel-api-keys`: `exc_{live|test}_{id}{secret}{checksum}` (token version 2, a 6-character CRC32 checksum). **Stored** only as `sha256` of the full token in `api_keys.key_hash` (hidden from serialization and excluded from the activity log), with the public `exc_{env}_{id}` part as the unique `key_prefix` for lookup and display. The plain key is flashed once (`apiKey` flash) and never stored or logged.
- **Checked** by `AuthenticateApiKeyMiddleware`, with the scope the route needs: the bearer key is hashed and looked up by hash. A revoked or expired key, a key without the scope, a deactivated owner or owner principal, or a key whose stored restrictions refuse the request is rejected on the next request; deleting a user revokes their keys (`revocation_reason = owner`).
- **Acts as its owner**, for that request only (no session): every policy and `Project::visibleTo` apply as in the UI, so a key never sees or does more than its owner. It is an API actor for `qiick/laravel-access`: `Gate::before` never gives it the super-admin or permission pass, and its scopes count only while the owner is _assigned_ the permissions they need (the super-admin grant never counts behind a key) and the owner principal is active. Only the owner may revoke a key.
- **Audit**: creation, revocation and the first use go to the `auth` activity log.
- **Rate limits**: 20 failed attempts per minute per IP (`API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`; then every attempt from that IP gets 429, a correct key included), and `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` (60) per key, plus optional per-key day and month quotas. The counters live in the configured cache store (never `array` outside tests: it does not persist between requests).

### 7b. MCP server

- MCP OAuth is on by default. The audited administrator setting in Integrations controls OAuth admission independently of API keys.
- The MCP route accepts an OAuth token or a personal API key with a usable resource scope (`AuthenticateApiKeyMiddleware`, 7a). It is outside the `web` group, so a browser session cannot drive the tools.
- The tools are the assistant's (7), run as the key's owner through `AssistantMcpToolAdapter`, limited to the tools enabled in Settings → AI. The write tools are listed and callable only for a key with the tool’s resource write scope, which only a creator whose role allows that write can grant; there is no in-app approval (the key is the consent, and the client asks before each call, helped by `readOnlyHint: false`). The same allowlists apply: never push tokens, API keys, user data or file paths (covered for both surfaces by `tests/Feature/Assistant/AssistantToolsTest.php`).
- What leaves the server: only the tool results a client asks for with a key a user created. Excubia never calls the client. Every call is in the `ai` activity log (`surface: mcp`, tool, kind and outcome). The log omits arguments and results.

### 8. Secrets in logs, errors and props

- `APP_DEBUG=false` and `LOG_CHANNEL=stderr` in the Docker image: no stack traces or `.env` values on error pages.
- Shared Inertia props carry the signed-in user (password, 2FA secret and codes and remember token are hidden), the effective permissions and role names, app name, theme and the sidebar modules; never settings secrets.
- The activity log records model changes except password, 2FA, remember-token and push-token columns, plus IP and user agent of the actor.
- Inertia DevTools is enabled only in the `local` environment.

### 9. Deployment

- **Docker image**: FrankenPHP running as `www-data`; the code under `/app` is owned by root and read-only for the app; only `/app/storage`, `bootstrap/cache` and Caddy's data are writable. Without `APP_KEY`, the entrypoint generates one into `storage/app.key` (mode 600) on the volume: back it up with the database.
- **TLS and proxies**: put a TLS reverse proxy in front and keep the app port private. For self-hosted deployments, set `TRUSTED_PROXIES` to explicit proxy addresses or CIDRs dedicated to trusted proxies. Catch-all trust allows clients that reach the app directly to supply their own forwarded IP and scheme. The Docker app warns about catch-all entries on production startup.
- **Browser cookies**: With the secure session setting enabled, the session, remember-me, CSRF, locale and UI preference cookies use the `__Host-` prefix, `Secure`, `Path=/` and no `Domain` attribute. Session and remember-me cookies remain `HttpOnly`. This is the default for an `https://` application URL. For local HTTP, `SESSION_SECURE_COOKIE=false` retains plain names. Enable the secure setting for HTTPS deployments, including behind a TLS proxy. Browsers require a fresh sign-in when cookie names first change.
- **Security headers** (qiick/laravel-http-basics `SetSecurityHeadersMiddleware`, every response): web pages, including the `/up` health page, get `X-Frame-Options: DENY` (no framing, against clickjacking), `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` and a `Permissions-Policy` that turns off camera, microphone, geolocation, payment and USB (WebAuthn for passkeys is untouched). API, MCP and machine health endpoints get the baseline (`nosniff`, referrer and permissions policies). An existing baseline header takes precedence. `Strict-Transport-Security` is sent on https requests when `config/http-basics.php` sets `security.hsts.max_age_seconds` above 0 (default `31536000`; set `0` in a reviewed commit when the proxy sends HSTS; #478). Behind a TLS proxy the request is https only when the proxy is trusted: set `TRUSTED_PROXIES` (Laravel Cloud's load balancer is trusted by the framework itself); `excubia:upgrade` warns when it is not. Every response carries `X-Request-Id`, which the logs record as `request_id`.
- **Content Security Policy**: The shared `strict` profile enforces `object-src 'none'`, `base-uri 'none'` and `frame-ancestors 'none'` on web responses. Vite and the inline appearance script use a fresh nonce for each rendered page. Standalone uploaded images carry the same restrictions in their sandbox policy. CSP is always enforced: `security.csp.mode` is `enforce` in `config/http-basics.php` and no environment variable can change it. Preserve the application's CSP at the reverse proxy.
- **Response caching** defaults to `Cache-Control: no-store, private` through `PreventSensitiveResponseCachingMiddleware`, including on Inertia payloads, authenticated JSON, protected downloads and errors. Successful public branding responses use their own cache policy. Reverse proxies and CDNs must honor `Cache-Control` from the app.
- **Uploaded branding files** are stored on the private disk and served with `nosniff` and a sandboxing CSP, so an SVG cannot run script.
- **Upload scanning** can be enabled for project logos and branding images. A detected infection or unavailable scanner blocks the request before any files or settings are saved. See [the ClamAV setup](self-hosting.md#upload-malware-scanning).

## Dependency audit

`composer audit` and `npm audit` reported no known vulnerabilities on 2026-11-07 (develop at the time of #51). Dependabot keeps both lock files current.

## Reporting

See [`SECURITY.md`](../SECURITY.md).
