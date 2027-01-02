# Upgrading Excubia

## Email verification and sensitive exports

After upgrading, **Forgot password?** sends links only to verified addresses. Active accounts with pending email verification are affected, including pending address changes made by the account holder or an administrator. New accounts created through **Users** or `excubia:create-user` must also verify their addresses. The operator-only first-owner setup treats the address as verified so the owner can sign in and configure mail. Use a mailbox the first owner controls.

Before deploying, run this read-only query on the instance database to identify affected accounts. Keep the results private.

```sql
SELECT public_id, email
FROM users
WHERE email_verified_at IS NULL AND deleted_at IS NULL AND is_active = TRUE
ORDER BY public_id;
```

1. If the person can still sign in, have them sign in with their existing credentials, choose **Resend verification email** on the verification screen, and open the link while signed in. They can then request a new password reset link.
2. If the person cannot sign in, an authorized administrator can set a temporary password in **Users → Edit** and share it through a trusted channel after checking the person's identity. This revokes the person's existing browser sessions, personal API keys, and connected app grants. They can then sign in, verify their current mailbox, and change their password. Follow the [super-admin recovery instructions](docs/self-hosting.md#recover-super-admin-access) if no administrator can sign in.

Every personal-data or activity-log export now asks for confirmation for that download. Changing the activity filters requires confirmation for the new request.

## Qiick package release candidates of 2027-01-02

The update includes Excubia Core rc.10, API Keys rc.13, Outbound rc.11, HTTP Basics rc.11 and MCP OAuth rc.15. Outbound rc.10 adds two columns, `webhook_endpoints.slow_strikes` and `webhook_endpoints.paused_until`, through the normal `excubia:upgrade` migrate step.

1. Run `php artisan excubia:upgrade --force` before the new release takes traffic. The new delivery worker sends nothing until both columns exist; the previous release ignores them, so old and new workers can overlap during the deploy. The per-organisation worker time restarts from zero once. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.11/UPGRADING.md#to-100-rc10)
2. The packages now keep secrets out of diagnostics: their tokens, request objects, consent page, idempotency records and webhook models refuse PHP `serialize()`, encode to JSON without secrets and show redacted values in `dump()` and `var_dump()`. Excubia needs no change. Code added to a deployment that caches or queues these objects must pass identifiers instead.
3. MCP OAuth failure reports now carry a stage summary, such as `MCP OAuth connected app revocation failed (RuntimeException).`, in place of the original message, and redact SQL. Update log alerts that matched the old messages. The `operation_id` of an `oauth_grant_revoked` audit entry is now an opaque UUID, not an `oauth_pending_revocations` row id. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.15/UPGRADING.md#100-rc15)
4. Monitored projects on Excubia Core rc.10 reject `cache.ttlHours` above `720` in `excubia.json` (exit `2`). [Excubia Core upgrade guide](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.10/UPGRADING.md#100-rc9-to-100-rc10)

## Qiick package release candidates of 2026-12-31

The update includes Excubia Core rc.9, Laravel Access rc.15, OIDC rc.14, API Keys rc.12, Outbound rc.9, Audit rc.17, HTTP Basics rc.10, Settings rc.9 and MCP OAuth rc.12. Outbound adds one table, `webhook_worker_time`, through the normal `excubia:upgrade` migrate step. The update also moves `spomky-labs/cbor-php` to 3.5.2 ([GHSA-g5f9-xc77-6mhq](https://github.com/Spomky-Labs/cbor-php/security/advisories/GHSA-g5f9-xc77-6mhq)).

1. Run `php artisan excubia:upgrade --force` as part of the deploy, before the new release takes traffic (an auto-deploy such as Laravel Cloud does this in its deploy command). Until the new table exists, `outbound:work-deliveries` fails on every run. Check that the deploy log ends with "Automated subset done" and whether a "Review step" follows.
2. Run `php artisan audit:verify --json`. Laravel Audit rc.17 lists signed initialisation records under a new `initialisations` key and exits `2` while one awaits review (breaks and gaps still exit `1`). An install that already ran the audit evidence migration (Excubia with Laravel Audit rc.14 to rc.16) gets none from this upgrade and should exit `0`. An install upgrading from Laravel Audit rc.13 or earlier gets one per chain, and `excubia:upgrade` then ends with a "Review step" that lists each one:
    1. Compare each listed chain with the snapshot and exports from before the upgrade. Acknowledge only initialisations dated at this deploy. Treat any other as an incident: check the deploy log and the `migrations` table first.
    2. Acknowledge each one with the printed command, for example `php artisan tinker --execute="Qiick\Audit\Audit::acknowledgeChainInitialisation(null, 1, '', App\Models\User::findOrFail(''));"`. Write your reason between the first pair of quotes and your stored user ID between the second. The package refuses an empty reason. `null` stands for the instance chain; another chain shows its organisation ID.
    3. Run `php artisan audit:verify --json` again: it must exit `0`. The retention job skips a chain while its initialisation awaits review.
3. Update monitoring that treats every non-zero exit of `audit:verify` alike if it should tell exit `2` (initialisation awaiting review) from exit `1` (break or gap).
4. Account recovery now revokes the person's own API keys and connected MCP apps and ends their other sign-ins: a password reset by email link ends every sign-in, and restoring a factor after a recovery-code sign-in keeps only that browser. The keys are recorded with the revocation reason `security`, in the same transaction as the new password or factor, so a failed revocation rolls the recovery back. Tell people who reset a password that integrations using their personal keys need new keys. Organisation-wide credentials of other people stay valid.
5. MCP OAuth clients whose stored redirect URI fails the stricter parsing (spaces, control characters, invalid ports, trailing dots) are now treated as blocked. Fix the redirect URI and unblock the client, or register a new one. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.12/UPGRADING.md#100-rc12)
6. Webhook delivery now carries each organisation's worker time across runs, and a run keeps taking due deliveries until `--limit` or the due work runs out. Excubia's scheduled `outbound:work-deliveries` runs without `--max-seconds`, so it needs no change; check any custom scheduler entry that passes `--max-seconds`, where a send may now use only a sixth of that budget. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.9/UPGRADING.md#to-100-rc9)
7. HTTP Basics refuses to boot when `config/cors.php` holds a camelCase key. Excubia ships no `config/cors.php`; a deployment that adds one must use the snake_case keys. Monitored projects on Excubia Core rc.9 mask more of exception messages (long URL path segments and `pw=` values): review saved exception searches. [Excubia Core upgrade guide](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.9/UPGRADING.md#100-rc8-to-100-rc9)

## Trusted proxies: no catch-all

Excubia now refuses to boot when `TRUSTED_PROXIES` holds `*`, `**`, `0.0.0.0/0` or `::/0`. Every request and Artisan command fails with an error naming the entry. Before you upgrade, replace a catch-all with the addresses of your reverse proxies as the app sees them: `127.0.0.1` for a proxy on the same host, the proxy container's address for a proxy on the same Docker network, or the Compose network's bridge gateway for a proxy on the Docker host. On Laravel Cloud and without a proxy, leave `TRUSTED_PROXIES` empty. See [HTTPS](docs/self-hosting.md#https).

## Excubia Core 1.0.0-rc.7

This dependency update requires no database migration. For monitored projects upgrading their own copy of the core, set `EXCUBIA_APP_URL` to the dashboard's base URL in the same environment as `EXCUBIA_APP_TOKEN`, including CI jobs and Laravel schedulers. With an environment token and a missing or blank environment URL, the push exits with status `2` before sending, even if `app.url` is set in `excubia.json`.

The numeric exit codes are unchanged. Rejected project inputs can now also return `2`. Delivery failures and strict-mode upstream failures can return `3`. Review saved searches and filters that match SQL, exception text or cache key prefixes. SQL masking follows the database driver and configured MySQL modes, exception masking covers more credential, email and host formats, and cache aggregates may use shorter prefixes. [Excubia Core upgrade guide](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.7/UPGRADING.md#100-rc6-to-100-rc7)

## Laravel Access rc.13 and Laravel OIDC rc.12

New first-admin provisioning grants the reserved role through the instance group. Existing assignments keep working. The local seeder warns and skips when instance super-admin setup is complete. `excubia:create-user --role=super-admin` reports an error in the same case. Sign in as an existing super-admin to manage other administrators. If nobody can sign in, follow [Recover super-admin access](docs/self-hosting.md#recover-super-admin-access).

Successful bootstrap retains the `role-sync` and `roles_synced` audit rows. Access emits `InstanceSuperAdminBootstrappedEvent` after commit, with no additional audit row in Excubia. The two package upgrades require no migration. [Laravel Access upgrade guide](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.13/UPGRADING.md) and [Laravel OIDC upgrade guide](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.12/UPGRADING.md).

## Qiick package release candidates of 2026-12-29

The update includes Excubia Core rc.5, Laravel OIDC and API Keys rc.11, and
HTTP Basics, Outbound and Settings rc.8. These updates add no database migration.
Use the normal `excubia:upgrade` flow.

- If this installation has its own `excubia.json`, the local system report now uses any configured queue names when probing queue posture. [Excubia Core Laravel API](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.5/docs/public-api.md#local-reports)
- If a sealed idempotency record cannot be read, the API can return `503 idempotency_unavailable` with `Retry-After`. Retry after that delay using the same key. [HTTP Basics upgrade guide](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8)
- `php artisan http-basics:check` now warns when idempotency shares the application default cache. Cache clears can remove retry state even when replay records use the database adapter. To switch, let in-flight writes finish and wait for the configured idempotency TTL after the last write. Then set `HTTP_BASICS_IDEMPOTENCY_CACHE_STORE` to a dedicated store with separate backing storage. [HTTP Basics upgrade guide](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.8/UPGRADING.md#100-rc7)
- First-time OIDC linking or provisioning by email requires an ASCII mailbox name. Existing issuer and subject links keep working. [Laravel OIDC upgrade guide](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.11/UPGRADING.md#100-rc10-from-100-rc9)
- API keys marked as exposed stop authenticating as soon as the exposure is recorded. Issue replacement credentials for any integrations still using them. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.11/UPGRADING.md#100-rc11)

## Push API under `/api/v1`

The push endpoints are now `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions`. No step is needed on upgrade: the unversioned paths keep working as deprecated aliases until Excubia 2.0 and answer with a `Deprecation` header and a `Link` to the new path ([API.md](docs/API.md#deprecated-unversioned-paths)).

- If a reverse proxy, firewall or WAF allows only the old paths, also allow `POST /api/v1/reports`, `/api/v1/runtime`, `/api/v1/exceptions` and `GET /api/v1/openapi.json` before monitored projects move.
- Upgrade the monitored projects to an excubia-core release that pushes to `/api/v1` before Excubia 2.0 ([compatibility.md](docs/compatibility.md)).

## Qiick package security releases of 2026-12-27

Laravel Access v1.0.0-rc.10 ([GHSA-7rvv-w5rp-w6m2](https://github.com/qiick-io/laravel-access/security/advisories/GHSA-7rvv-w5rp-w6m2)), MCP OAuth v1.0.0-rc.11 ([GHSA-h4cv-jrq6-fh72](https://github.com/qiick-io/laravel-mcp-oauth/security/advisories/GHSA-h4cv-jrq6-fh72)), Laravel Audit v1.0.0-rc.16 ([GHSA-c6mc-4387-6jgj](https://github.com/qiick-io/laravel-audit/security/advisories/GHSA-c6mc-4387-6jgj)) and Outbound v1.0.0-rc.7 ([GHSA-m74w-v24f-9vjr](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-m74w-v24f-9vjr)).

1. Before you deploy, check every process that will run the new version: queue workers, scheduler and, for an auto-deploy, the environment's command runner. Webhook sends resolve DNS through a PHP CLI helper, so `proc_open` must be enabled and a PHP CLI on the `PATH`. `php -r 'var_dump(function_exists("proc_open"));'` must print `bool(true)` and `command -v php` must print a path. The Docker image already meets both. Fix the environment first if either fails, because webhook delivery breaks otherwise.
2. Put the app in maintenance mode and pause the queue workers and the scheduler, so no scheduled webhook delivery, audit seal or activity purge starts. Let active delivery attempts finish. Still on the old version, run `php artisan audit:verify --json`: it must exit `0`, or investigate before you upgrade. Then take a database snapshot and keep it, with any audit exports, as protected evidence for the review in step 4. On Laravel Cloud, use `EXCUBIA_MAINTENANCE_SECRET` as in the 2026-12-26 steps below.
3. Deploy and run `php artisan excubia:upgrade --force`. It adds one table, `webhook_encryption_conversions`, which records that the webhook encryption conversion is complete. An install that already ran the 2026-12-26 upgrade needs no further conversion. An install still on Outbound rc.5 follows the 2026-12-26 steps below, using the same command. The deployment's webhook timeout now caps every endpoint's timeout.
4. The same run adds `retention_digest` to `activity_log` and creates `audit_chain_evidence`, then records checkpoints and retention signatures for the rows already sealed. Keep the `APP_KEY` and any previous keys that signed retained entries available, and include `audit_chain_evidence` in database backups and restores. `excubia:upgrade` then seals and verifies the audit chain itself. It still stops on a break. Positions that earlier releases purged without a retention receipt are historical gaps that await a trusted review. Then the upgrade finishes, but `audit:verify` exits `1` and the retention job skips those chains until the review is recorded. In that case the upgrade ends with a "Review step" that lists each gap with its chain and seal positions ([Laravel Audit upgrade guide](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.16/UPGRADING.md#from-100-rc15-to-100-rc16)):
    1. Compare each listed range with the snapshot and exports from step 2. A gap is expected only where the old version purged entries past their retention period. Investigate anything else, and restore the snapshot if you cannot explain it.
    2. For each confirmed chain, record one acknowledgement. The upgrade prints the command with the chain and the first positions filled in, and with an empty reason and user ID, for example `php artisan tinker --execute="Qiick\Audit\Audit::acknowledgeHistoricalGaps(null, [2], '', App\Models\User::findOrFail(''));"`. Write your own reason for the review between the first pair of quotes, stating what you compared and found. Put your stored user ID between the second pair. The package refuses an empty reason. `null` stands for the instance chain; another chain shows its organisation ID. Pass only positions from the report you reviewed.
    3. Run `php artisan audit:verify --json` again. It must exit `0`, with an empty `reviews` key.
5. Before you reopen traffic, check for MCP OAuth redirect host blocks. Excubia has no screen for them, so the table is normally empty. If `php artisan tinker --execute="echo DB::table('oauth_blocked_redirect_hosts')->where(fn (\$query) => \$query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();"` prints more than `0`, reapply the active blocks in `php artisan tinker` so the current policy covers existing clients. Reapplying keeps each block's match mode and reason:

    ```php
    Qiick\McpOAuth\Models\OAuthBlockedRedirectHost::query()
        ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
        ->get()
        ->each(fn ($block) => app(Qiick\McpOAuth\Actions\BlockRedirectHostAction::class)
            ->execute($block->host, null, $block->match_mode !== Qiick\McpOAuth\Models\OAuthBlockedRedirectHost::MATCH_MODE_EXACT, $block->reason));
    ```

6. Once `excubia:upgrade` prints "Automated subset done", restart the workers and the scheduler together on the new version and leave maintenance mode.

If the run stops after the audit evidence was written, for example because recording the migration failed, run `php artisan excubia:upgrade --force` again. The evidence migration then verifies the existing evidence and completes without changes. If it stops with "Audit chain evidence is already initialised but does not verify against the activity rows", keep maintenance mode on, run `php artisan audit:verify --json` and investigate, or restore the snapshot, before you migrate again.

The settings change log now records whether a secret was submitted as `secret_update_present`. Older entries keep `secret_keys_updated`. Laravel Access needs no step: Excubia already sets `permission.teams` to a boolean and binds `ActiveUsersContract`. A repeated account erasure may report fewer retained principal IDs, because the eraser now uses stored account links.

## Qiick package release candidates of 2026-12-26

### Webhook encryption

This upgrade changes the encrypted webhook headers, signing secrets and delivery bodies in place ([GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h)). A new `upgrade_steps` table records when the conversion has committed.

1. Put the app in maintenance mode, stop the queue workers and scheduler, and let active webhook delivery attempts finish. Back up the database and keep its `APP_KEY` available for recovery. For push-to-deploy, follow the Laravel Cloud steps below before triggering deployment.
2. Deploy the new code and dependencies. For a Composer install, run `php artisan excubia:upgrade --force`. With Docker Compose, stop `app`, `queue` and `scheduler` before replacing the image, start the new `app` first, and wait for it to be healthy. Both upgrade paths finish the other package checks before running `excubia:upgrade-outbound`.
3. If you manage migrations and checks yourself, clear the configuration cache, run your migrations and other package checks, then run `php artisan excubia:upgrade-outbound`. Leave `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` unset. The command commits the legacy conversion and marker only when `outbound:check` succeeds. Subsequent runs refuse legacy ciphertext.
4. Restart the workers and scheduler together on the new version, then leave maintenance mode.

If the conversion or its check fails, the transaction rolls back. Keep the workers stopped and investigate the reported problem before retrying. If you suspect unauthorised database writes, follow the package's replacement and recovery instructions before converting existing values. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#encrypted-columns)

**Rollback after a successful conversion.** If the deployment fails after the conversion commits, keep maintenance enabled while you repair and redeploy the new version. To go back to rc.5, restore the pre-upgrade database snapshot before bringing the old version back into service. A code-only rollback leaves the old workers unable to read the converted values. Restoring a pre-upgrade snapshot on the new version requires running the conversion again.

#### Laravel Cloud push-to-deploy

1. Check that the deploy command runs `php artisan excubia:upgrade --force`, `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` is unset, and `APP_MAINTENANCE_DRIVER` is unset or `excubia`. Set the health check to `/health/live` so it stays healthy during maintenance.
2. Before pushing the upgrade, set `EXCUBIA_MAINTENANCE_SECRET` to a long random value and redeploy the current revision. The environment flag survives the replacement of the serving replicas. It pauses ordinary queue workers and scheduled tasks. Stop any independent delivery workers too. Check that `/login` returns `503` and `/health/live` returns `200`, let in-flight deliveries finish, and take a database snapshot.
3. Trigger the new deployment. Check its output for `Running outbound:reencrypt`, `Running outbound:check` and `Automated subset done`. Leave the maintenance flag set if deployment fails. Cloud's code rollback cannot restore the snapshot.
4. Remove `EXCUBIA_MAINTENANCE_SECRET` and redeploy the new revision. Confirm `/health/ready` returns `200` and send a test event from **Settings → Integrations**.

### API keys, audit and settings

- **API key quotas** start new minute, day and month windows at cutover. Keep Laravel's scheduler running after the upgrade so database-backed quota counters get pruned. [API keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.9/UPGRADING.md#100-rc9)
- **Audit erasures** run through `AuditEraser` in Excubia, which already passes API key identifiers to the eraser. For earlier erasures that left undecodable audit entries, use the [package's read-only audit query](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.12/UPGRADING.md#find-erased-entries-that-php-cannot-decode) and repeat the audit erasure for affected people with the same identifiers on rc.12. `excubia:resume-erasures` only resumes unfinished cases. Run `php artisan audit:verify` after the cleanup. Review [the expanded redaction rules](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.12/UPGRADING.md#more-names-are-redacted) for any custom logged fields.
- **Settings erasures** may need repeating if an older node (rc.5 or earlier) ran an erasure after the `settings_group_revisions` table was added. Once all nodes are updated, follow the [settings upgrade guide](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.7/UPGRADING.md#100-rc6-to-100-rc7) for affected revisions. If you parse `settings:verify` output, handle the new JSON lines before the counts.
- **HTTP Basics 1.0.0-rc.6** needs no migration. The app does not start when a host in `HTTP_BASICS_OUTBOUND_HOSTS` ends with a dot, such as `example.com.`. Remove the dot before you deploy. [HTTP Basics upgrade guide](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.6/UPGRADING.md#100-rc6)

## Qiick package release candidates of 2026-12-25

**Before you deploy, run `php artisan config:clear`.** A configuration cache built with the old version holds the removed key `oidc.remember`, and the new version does not start with it. If the app already stopped with `oidc.remember was removed`, delete `bootstrap/cache/config.php`. Rebuild the cache after the deploy.

Then follow the [normal deploy procedure](docs/runbooks/deploy.md#deploy-or-upgrade) and restart long-lived workers. What changes:

- **MySQL and MariaDB:** the upgrade widens `activity_log.description`. It copies the whole table, and every request or job that logs an event waits until the copy ends. Externa measured 85 seconds on MySQL with 1.9 million entries. Deploy in a quiet period if your log is large.
- **SSO.** When an administrator turns SSO off, everyone who signed in through SSO is signed out on their next request, including that administrator.
- **SSO roles.** When a login has no readable role claim, the roles stay as before and the log has one warning. If you see it at every login, check the scopes and the claim name.
- **SSO email addresses.** An address with an internationalised domain can now sign in. A new account stores the ASCII form of the domain.
- **Post-logout address.** `oidc.post_logout_redirect_uri` must be an absolute URL. Run `php artisan oidc:check`.

## Qiick package release candidates of 2026-12-24

**Before you deploy, run `php artisan settings:verify` on the version you have now.** The new `laravel-settings` no longer reads secrets in the formats of its betas (`v2` and `laravel-v1`). If the command reports secrets without row binding, run `php artisan settings:reencrypt` and verify again, still on the old version. If you already deployed, follow [Legacy secrets](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.6/UPGRADING.md#legacy-secrets).

Then follow the [normal deploy procedure](docs/runbooks/deploy.md#deploy-or-upgrade) and restart long-lived workers. Two package migrations run:

- **Two indexes on the MCP OAuth token tables.** PostgreSQL blocks writes to them while it builds the indexes.
- **A new table, `settings_group_revisions`.** Existing settings do not change.

What else changes:

- **SSO (GHSA-mx9r-g2h5-v4qc).** Auto-link needs a verified email on the Excubia account. Excubia already required it. An account that an admin creates counts as verified. After an email change the person must open the verification link before SSO can link the account.
- **SSO sessions.** `php artisan oidc:check` fails for `SESSION_DRIVER=cookie` while SSO is on. Use `database`, `redis` or `file`.
- **API keys.** The app does not start when `API_KEYS_ROTATION_GRACE_HOURS` is above the maximum of 168 hours, or `API_KEYS_EXPIRY_NOTICE_DAYS` is above 36,500.
- **API key quotas.** `php artisan api-keys:check` now warns when the quotas share the default cache store, because `cache:clear` then resets them. The warning does not stop the deploy. To give them their own store, see the [package upgrade notes](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8).
- **Monitoring.** While the cache store is unreachable, the MCP OAuth endpoints and `/mcp` answer 503 instead of 500. A back-channel logout that cannot be stored answers 400 instead of 500.
- **Passwords.** A new password that is only spaces, the account's own email address, or a repeated word such as `excubia` is refused, also with digits or symbols added to the address or word.

## Qiick package security releases of 2026-12-23

No migration. Restart long-lived workers after the deploy.

- **API keys (GHSA-q7j7-787f-6jrg).** An IP allowlist entry that covers the whole IPv4-mapped block, such as `::ffff:0:0/96`, used to allow every IPv4 address. It is now invalid, and a key that holds one is refused from every address. Before you deploy, list the affected keys with the query in the [package upgrade notes](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.7/UPGRADING.md#100-rc7). Replace each one with a new key that lists the IPv4 addresses or ranges it needs.
- **API key checks.** `php artisan api-keys:check` now checks the cache store that the limiter really uses, behind `failover` and memoized stores, and fails in production for `array`. `php artisan api-keys:notify-expiring` now exits 1 when every due notice failed.
- **MCP OAuth (GHSA-hfwj-wjw8-8w2w).** An authorization request with `prompt=none` returns to the client only when the signed-in user has an active grant for it. Any other request gets HTTP 400 `interaction_required` in Excubia. A client that uses `prompt=none` to detect a missing sign-in or consent must start a normal authorization request instead. [Package upgrade notes](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8).

## Activity log retention settings

No migration, database reset or manual step with the default `CACHE_STORE=database`.

- **Cache store.** The activity log purge now requires a cache store with shared locks: `database` or `redis`, with the same backend and `CACHE_PREFIX` on every server. With `array`, `null` or a `failover` store that contains one of them, `php artisan audit:check` fails, which stops `excubia:upgrade` and the Docker start.
- **More entries are kept.** The purge now keeps the newest 10,000 entries of each log even past 365 days (730 for the security logs). To delete by age only, as before, set **Latest entries kept per log** to 0 in **Settings → General → Activity log retention**.
- **Deploy away from 03:00 UTC.** The previous release schedules the purge under a different lock name, so an old and a new scheduler that are both running at 03:00 UTC would each start one. Do not deploy between 02:50 and 03:10 UTC, or stop the old scheduler before the new one starts. An overlap deletes nothing inside the 365 and 730-day limits, but the old release ignores the saved settings.
- **Bounded runs.** Each daily purge processes at most 20,000 entries, counting both the entries it deletes and those it reads to remove visitor details, and stops after about 30 seconds. A run also stops when it waits 5 seconds for a lock or a query takes 10 seconds. MySQL has no time limit for a running `DELETE` or `UPDATE`: a `DELETE` removes at most 1,000 entries by primary key and an `UPDATE` changes one, so they stay short. The next run continues.
- **Old entries lose their visitor details for good.** The purge removes the IP address, user agent and sign-in identifier from entries that **Latest entries kept per log** keeps past the maximum age, and never before 730 days. The entry itself stays, and entries under a legal hold are not touched. Only a database backup can bring the values back. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before you upgrade (with Docker, in the `.env` of the Compose file).
- **Rollback.** Deploy the previous version. The saved settings are ignored and the purge returns to age only. Rolling back the code does not bring back visitor details that a purge has already removed. That needs the database backup taken before that purge.

## Qiick package release candidates of 2026-12-22

Follow the [normal deploy procedure](docs/runbooks/deploy.md#deploy-or-upgrade) to run the package checks, rebuild any deployment caches and restart long-lived workers. The packages use the existing schema.

- **Audit.** Unset a blank `AUDIT_CHAIN_KEY` to use the Laravel key, or retain your existing valid dedicated key. Review custom audit settings against the [package upgrade guide](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.5/UPGRADING.md#from-100-rc4-to-100-rc5) before booting the new release. After upgrading, clear affected cache entries and remove affected queued payloads that contain audit models serialised by older versions. Requeue the work from its source records where needed.
- **Access and OIDC.** Keep `ACCESS_STEP_UP_OIDC_MFA_ACR` empty or map issuer URLs to non-empty lists of assurance strings. When rotating `APP_KEY`, retain the old keys in `APP_PREVIOUS_KEYS` so existing step-up state and live TOTP replay claims remain recognisable. Restart workers with the same key configuration. If OIDC auto-linking is enabled, verify matching local email addresses, resolve case-insensitive duplicates and confirm that the provider supplies verified addresses and returns a Bearer token type.
- **Webhook delivery.** Let in-flight attempts finish and restart delivery workers together. Review custom numeric limits and destinations against the [outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.4/UPGRADING.md#to-100-rc4).
- **API keys.** Check any configured wildcard origin restrictions against the [updated Public Suffix List](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.4/CHANGELOG.md#100-rc4---2026-12-22). Keys with a wildcard over a newly listed suffix fail closed. Version rc.5 (GHSA-xv4f-7x24-x8gj) also refuses stored wildcards over a domain with an active `*.domain` rule in that list. Its quota limiter needs `CACHE_STORE=database`, `redis` or another store with shared locks, or `php artisan api-keys:check` fails. Replace all web replicas together so they share the same quota counters. Requests over a quota receive HTTP 429 with `Retry-After`. [Package upgrade notes](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.5/UPGRADING.md#100-rc5).
- **MCP OAuth.** If external cron runs Passport retention, use `passport:purge --expired --hours=720` for the default refresh token lifetime. Increase the window to at least 24 hours per day of the longest refresh token lifetime still in use.

## Qiick package release candidates of 2026-12-21

This update from the 17 December package RCs needs no database reset, new migration, or password reset. Follow the [normal deploy procedure](docs/runbooks/deploy.md#deploy-or-upgrade) to run the package checks, rebuild any config and route caches used in production, and restart long-lived workers.

- **MCP clients must reconnect once.** The new default in `laravel-mcp-oauth` rejects authorization codes and refresh tokens issued by the previous build with HTTP 400 `invalid_grant`. Restart incomplete authorizations and re-authorize connected clients when they next refresh. Existing access tokens stay valid until expiry or revocation. Deploy the same version and application key across all issuer replicas in one cutover. Rolling back also requires clients holding codes or refresh tokens issued by this build to re-authorize.
- **Webhook delivery.** Let in-flight delivery attempts finish before switching versions, then restart all delivery workers on the new version together. A single [Laravel Cloud deployment](https://laravel.com/cloud/docs/deployments) covers this step when it manages the scheduler and workers together. If the deployment rolls the scheduler and workers separately, pause the delivery schedule for the cutover. A receiver's `Retry-After` above the configured cap or 30 days now exhausts the delivery with `retry_after_exceeds_cap`. Any custom retry jitter or cap must be zero or positive.
- **Password sign-in.** Rejected attempts have a 500 ms minimum delay through `auth.timebox_duration`. Before deploying, verify that account lookup and both password verification passes fit within the budget on the slowest production instance under expected load. Adjust the integer in `config/auth.php` in microseconds if needed. The supported range is 500,000 to 5,000,000.
- **API key notices.** Asynchronous expiry and legacy-format notices run as one job per notice on the default queue in Excubia. The command reports them as queued until delivery. Update any monitoring that parses the command's counts.
- **Custom settings.** Keep the existing OIDC callback registered at the provider (`/auth/oidc/callback` for the shipped config). Validate any pinned MCP spec revision as a real calendar date and remove any retired published OAuth or CIMD switch keys. If a stored JSON setting falls back to its default because a number exceeds the finite float range, `php artisan settings:verify` identifies the affected rows so you can correct them.

## Uploaded logos and favicons

`php artisan excubia:upgrade` deletes old SVG and SVGZ uploads from the branding and project logo directories
on the active and original storage disks and clears their saved references. The default branding and project
initials appear until you upload a supported PNG, JPEG, WebP or ICO replacement.

The migration-owning Docker container runs the same cleanup during startup. If your deployment manages
migrations outside the container, run `php artisan excubia:purge-legacy-branding --no-interaction` after
migrating and before starting the application.

## Public UUIDs for API and MCP records

The report ingest response returns a UUID string in `reportId`. In MCP, report, exception group,
alert mute and maintenance window identifiers are UUID strings. Refresh identifiers through the
read tools before calling a write tool or comparing saved reports.

Session JSON and dashboard project, report, user, exception group and finding identifiers also use
UUIDs. Use public UUIDs for project and user routes that take an ID. Refresh existing links to an
individual exception. Activity log user filters, exception and finding bulk selections and
assignment requests take UUIDs. Activity properties and personal-data exports use the same public
UUIDs for references to these records. The activity log index and export hide legacy numeric
reference properties.

Existing beta databases need a reset because the UUID columns are added in the table creation
migrations. Back up the database before changing code and wait for the operator's production reset
decision. A disposable beta database can be recreated with `php artisan migrate:fresh --seed`.

## Unnamed routes show their URI template

A monitored app on `qiick/excubia-core` 1.0.0-rc.3 or later, which records the URI template of a route without a name (qiick-io/excubia-core#326) sends `/mcp/{server}` with its HTTP method where it sent `unnamed`. Named routes keep their name, and a request without a matched route stays `unnamed`. Never the URL, an id or a query string. Excubia stores and shows the value as it arrives: there is no migration, no configuration and nothing to do on this side. Series already stored as `unnamed` stay as they are and age out with the retention period; a route then appears twice in a range that spans the core upgrade.

The runtime summary of a project (MCP `get-runtime-summary`, the assistant) now carries `cache.hint` next to `hits`, `misses` and `hitRate`. It explains empty cache statistics: the range holds no cache events, either because the app did not use its cache or because the `cache` runtime type is off (the default in excubia-core; set `runtime.cache.enabled` in the project's `excubia.json`). `hint` is `null` once cache events arrive.

- **Rollback:** deploy the previous version. Nothing stored changes.

## Request correlation IDs

Every response carries `X-Request-Id`. A well-formed client value is preserved, otherwise Excubia generates a UUID. The same value is recorded in request logs as `request_id`. No database reset is required.

## Personal-data export cells are scalars

The qiick packages move to the release candidates of 2026-12-17: `laravel-oidc` and `laravel-settings` `1.0.0-rc.3`, `laravel-mcp-oauth` `1.0.0-rc.4`, and `laravel-api-keys`, `laravel-audit`, `laravel-http-basics` and `laravel-outbound` `1.0.0-rc.2`. `laravel-access` stays on `1.0.0-rc.4`. There are no migrations, configuration changes or new environment keys. Deploy the code and dependencies together as usual.

The file from **Settings → Profile → Export my data** and `excubia:export-personal-data` changes for settings rows. Every cell of a row is now a scalar or `null`:

- In `packages.settings.settings`, `value` and `metadata` are JSON text, where they were nested objects and lists. Decode them with a JSON parser to read their members.
- A secret setting is `"value": null` with `"is_secret": true`, where it was `"value": {"value": null, "secret": true}`. Every row of the person's own settings carries `is_secret`.

- In `packages.excubia.users`, the presence rows for the password, two-factor secret and recovery codes carry `"is_secret": true`, where they carried `"secret": true`.

Update any script that reads these cells from an export file. Store names, `basis` values and Excubia's own tables are unchanged. Excubia keeps idempotency records in the cache and uses the default audit anonymiser, so the same rule in `laravel-http-basics` and `laravel-audit` changes nothing in the file.

`laravel-oidc` and `laravel-outbound` require Guzzle 7.19.1 or 8.8.1 and later. Excubia already locks a fixed release.

## Language negotiation

API and MCP clients can send `Accept-Language`. Excubia returns its negotiated BCP 47 language in `Content-Language` on success and error responses, with `Vary: Accept-Language` on those machine routes. Supported languages are English, Italian and German. No database reset is required.

## Shared identity confirmation

Deploy Laravel Access RC.4 or later with the application's normal additive migrations before serving requests to the new version. The migrations create separate tables for confirmation state and recovery-code generation. Existing accounts, authenticators, and browser sessions keep their data. Confirm that all application nodes use the same application key, writer database, server-side session store, and rate limiter.

Security and Sessions prompt again the first time they are opened after this upgrade. Confirmation expires after five minutes. Sensitive writes use a fresh, single-use confirmation tied to the action and what was submitted. Open drafts stay in the originating browser tab while you confirm. The named Fortify password and passkey confirmation routes still support their original browser responses.

Linked SSO uses the existing registered OIDC callback. SSO-only accounts without an eligible local factor lose access to **Settings → Security** and **Sessions** if the provider sends neither `mfa` nor `hwk` in the signed `amr` and sends no agreed MFA `acr`. Configure each provider before upgrading. Set `ACCESS_STEP_UP_OIDC_MFA_ACR` to a JSON object such as `{"https://identity.example.org":["urn:example:mfa"]}` for exact issuer-specific values. Test fresh, same-account confirmation at each issuer with an SSO-only account. The Account recovery page remains available with instructions to contact the operator.

A user with only a local password can use it for an email change, password change, or account deletion. Users with passkeys or an authenticator may need stronger evidence. Account deletion also requires typing the account name. A saved recovery code can confirm enrollment of a replacement passkey, including on an SSO-linked account with an authenticator app. See [Identity confirmation](docs/identity-confirmation.md) for user-facing instructions.

After signing in with a saved recovery code, users go to Account recovery to verify a new authenticator app or add a passkey before confirming sensitive changes. Successful enrollment replaces the saved recovery codes and sends a security notification.

To roll back the application, deploy the previous code and dependencies together. Leave the additive tables and columns in place. The older code does not use confirmation records created by the newer version.

## Machine-readable HTTP errors

HTTP failure objects from Excubia ingest and MCP include an `error` string alongside `message`. Clients that validate response objects against a closed schema must allow the new field. MCP protocol errors keep their JSON-RPC structure. No database reset is required.
