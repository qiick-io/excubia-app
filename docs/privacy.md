# Privacy

What personal data Excubia stores, why, for how long, where it goes, and how a person's data is
erased (fleet convention F29). Excubia sends no telemetry. The monitored projects push health,
runtime and exception data, which is about software, not people, except where noted below.

For the cookies, browser-storage keys and third-party origins the browser contacts, see [browser-storage-and-third-parties.md](privacy/browser-storage-and-third-parties.md).

## Personal data

| Table and columns                                                                                                                                                                                         | What and why                                                                                                                                                                                     | Kept until                                                                                                                                                                                                                                                                                                               |
| --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `users`: `first_name`, `last_name`, `email`, `username`, `email_set_at`, `username_set_at`, `last_login_at`, `last_login_ip`, `locale`, `timezone`, password and two-factor secrets (hashed or encrypted) | The dashboard account and its sign-in                                                                                                                                                            | Erasure                                                                                                                                                                                                                                                                                                                  |
| `sessions`: `user_id`, `ip_address`, `user_agent`                                                                                                                                                         | Signed-in sessions                                                                                                                                                                               | Session lifetime, or erasure                                                                                                                                                                                                                                                                                             |
| `browser_sessions`: `public_id`, `user_id`, `ip_address`, `user_agent_summary`, `is_remembered`, `authenticated_at`, `last_activity_at`, `expires_at`, `revoked_at`                                       | Session list and revocation history                                                                                                                                                              | Unrevoked rows expire at the session deadline. Revoked rows are pruned one absolute session lifetime after revocation. Erasure deletes both immediately.                                                                                                                                                                 |
| `password_reset_tokens`: `email`                                                                                                                                                                          | A pending password reset                                                                                                                                                                         | 60 minutes, or erasure                                                                                                                                                                                                                                                                                                   |
| `passkeys`                                                                                                                                                                                                | Passkey credentials and their names                                                                                                                                                              | Erasure                                                                                                                                                                                                                                                                                                                  |
| `user_identities` (qiick/laravel-oidc)                                                                                                                                                                    | The SSO subject linked to the account                                                                                                                                                            | Erasure                                                                                                                                                                                                                                                                                                                  |
| `agent_conversations`, `agent_conversation_messages`, `agent_conversation_contexts`                                                                                                                       | Assistant messages, owner, organisation and tool approvals                                                                                                                                       | 60 days of inactivity by default, individual deletion or user erasure                                                                                                                                                                                                                                                    |
| `notifications`                                                                                                                                                                                           | In-app alert notifications                                                                                                                                                                       | Erasure                                                                                                                                                                                                                                                                                                                  |
| `principals`: `name`                                                                                                                                                                                      | The user's principal (qiick/laravel-access), owner of API keys                                                                                                                                   | Anonymised at erasure; the row stays as an erased tombstone                                                                                                                                                                                                                                                              |
| `api_keys`: `name`, `description`, `last_used_ip`, `last_used_user_agent`, `created_by`, `revoked_by`, `revocation_note`                                                                                  | Personal API keys and who acted on them                                                                                                                                                          | Anonymised at erasure; the revoked row stays                                                                                                                                                                                                                                                                             |
| `oauth_access_tokens`: `user_id`, `client_id`, `scopes`; `oauth_refresh_tokens`; `oauth_auth_codes`: `user_id`, `client_id`, `scopes`                                                                     | Which AI clients act for the person, and with what access. The tokens themselves are not stored, only their ids                                                                                  | By default an authorization code works for 10 minutes, an access token for 60 minutes and a refresh token for 30 days. Expired rows stay until the client is deleted, the account is erased or the operator runs the purge below                                                                                         |
| `oauth_grant_bindings`, `oauth_auth_code_exchanges`, `oauth_pending_revocations`: `user_identifier`, `principal_id`, organisation (qiick/laravel-mcp-oauth)                                               | Tie each token to the approval it came from, so that disconnecting an AI client ends all its tokens                                                                                              | Bindings: 90 days after they are revoked or expire. Exchanges: until the code expires or, without an expiry date, the approval is revoked. Pending revocations: until completed. Erasure deletes them                                                                                                                    |
| `oauth_consent_records`: `user_identifier`, `principal_id`, client name, redirect address, scopes, decision, `locale`, `ip_address`, `user_agent`, `correlation_id` (qiick/laravel-mcp-oauth)             | Evidence of who allowed or refused an AI client, and what the page showed                                                                                                                        | A refusal: 90 days. An approval: while it is active, then 90 days. At erasure the personal values are removed and the decision stays for up to 90 days                                                                                                                                                                   |
| `oauth_clients`: `name`, `redirect_uris`; `oauth_client_metadata`: `contacts`, `client_uri`, `logo_uri`, `tos_uri`, `policy_uri`, `metadata_document` (qiick/laravel-mcp-oauth)                           | What an AI client said about itself when it registered. The name, the addresses and the contacts are free input and can name a person, for example "Ana's laptop" or a developer's email address | Never approved: 24 hours after registration. Approved: no time limit, unless the client is revoked, then 90 days. The erasure and the export of an account leave these rows out, as below                                                                                                                                |
| `oauth_blocked_redirect_hosts`: `created_by`, `reason` (qiick/laravel-mcp-oauth)                                                                                                                          | Which administrator blocked an address for AI clients, and why. Excubia has no screen for this, so the table is normally empty                                                                   | Until the block is deleted; erasure removes the author and the reason and keeps the block                                                                                                                                                                                                                                |
| `activity_log`: `causer_*`, `subject_*`, `properties`, `attribute_changes`                                                                                                                                | The audit trail of changes and sign-ins                                                                                                                                                          | Activity log retention setting (365 days by default, 730 for the security logs, and the newest 10,000 entries of each log, which lose the IP address, user agent and sign-in identifier once past the longer of the maximum age and 730 days); at erasure the person's values in the payloads are replaced by `[erased]` |
| `webhook_deliveries` (qiick/laravel-outbound): `subject_public_id`, the encrypted payload                                                                                                                 | An alert webhook about an assigned finding names the assignee                                                                                                                                    | Payload 30 days at most; at erasure a pending delivery is cancelled and every payload about the person is dropped                                                                                                                                                                                                        |
| `alert_logs.summary` and `subject_public_id`, other users' `notifications.data`, queued alert messages                                                                                                    | An alert about an assigned finding names the assignee                                                                                                                                            | Alert history retention; at erasure the alerts are found by the person's public id (never by text), the name becomes `[erased]`, a message still queued sends `[erased]` instead, and failed alert jobs that name them are deleted                                                                                       |
| `findings.assigned_user_id`, `exception_groups.assigned_user_id`                                                                                                                                          | Who works on a finding or an exception                                                                                                                                                           | The assignment, or erasure (the link points at the tombstone)                                                                                                                                                                                                                                                            |
| `erasure_requests`: `subject` (encrypted), `user_id`                                                                                                                                                      | An erasure in progress                                                                                                                                                                           | The end of the erasure: both become null when the case closes                                                                                                                                                                                                                                                            |

Settings → Browser sessions shows the IP address and a summary of the browser and operating system for the signed-in user's own sessions.

**AI client connections.** `MCP_OAUTH_REVOKED_RETENTION_DAYS` changes the 90 days in the table and `MCP_OAUTH_UNUSED_CLIENT_RETENTION_HOURS` the 24 hours.

A client registers before anyone signs in, and several people can use the same one. Excubia cannot tell whether its name or contacts belong to an account, so erasing or exporting an account does not include them. If a request concerns such a value, look for it in both tables. Excubia has no screen that deletes a client. Delete its row from `oauth_clients`. The hourly `mcp-oauth:prune-unused-clients` task then deletes its metadata, tokens and codes, and the client has to register and be approved again.

Excubia does not schedule the purge of expired OAuth tokens and codes. To delete them, run `php artisan passport:purge --expired --hours=720` daily. The 720 hours fit the default refresh token lifetime of 30 days. Use at least 24 hours for each day of the longest lifetime that any token still in use was issued with, also when you have lowered `MCP_OAUTH_REFRESH_TOKEN_TTL_DAYS` since. A shorter window can delete rows that detect a stolen refresh token.

## Local passwords

Excubia stores the Argon2id hash of a local password in `users.password` to verify sign-ins. A password change replaces that hash. Account erasure replaces it with a hash of a random value and deactivates the account.

When an administrator turns on the Have I Been Pwned check and a user sets a new password, the server sends a padded HTTPS range request to `api.pwnedpasswords.com`, operated by Have I Been Pwned. The request carries the first five hexadecimal characters of the password's SHA-1 digest and ordinary network metadata such as the app server's IP address. Excubia compares the returned suffixes locally. [Have I Been Pwned API documentation](https://haveibeenpwned.com/API/v3#PwnedPasswords).

The lookup is transient. If the provider is unavailable, the application log records a generic warning and the HTTP status when available.

## Uploaded images

If the operator [enables upload scanning](self-hosting.md#upload-malware-scanning), Excubia streams the bytes of new project logos and branding images to the configured ClamAV daemon before saving them. It sends only the image bytes and the scanner protocol framing. It logs generic warnings for detections and unavailable scans. The operator controls the daemon and its network access.

## Processors and outbound destinations

Alert channels the operator configures (Slack, Telegram, email, the
alert webhook) receive alert text, which names an assignee. An AI provider receives questions and
report data only when the operator turns the assistant on; tools never return user data. The optional Have I Been Pwned check, off by default, sends a 5-character SHA-1 prefix (see [Local passwords](#local-passwords)).

The mail server the operator configures receives the recipient's address and the text of account, alert and digest emails. With SSO on, the identity provider takes part in each sign-in. With the S3 files disk, the bucket stores the uploaded images.

For optional [remote security logging](runbooks/security-audit.md), the operator's collector receives event metadata, correlation IDs, the actor and subject's public identifiers, and the source IP recorded in the audit row. The export is off by default. The operator's legitimate interest is detecting and investigating security incidents. Where the GDPR applies, assess whether the collection is necessary for that purpose and balance it against the rights of the people affected. Restrict access to incident responders and set collector retention, including the shipper buffer and Docker log retention, to a period no longer than the source IP stays in the audit log: the configured retention (365 days by default, 730 for the security logs), and for the newest entries that are kept longer, the longer of the maximum age and 730 days. [GDPR Article 6(1)(f) and Recital 49](https://eur-lex.europa.eu/eli/reg/2016/679/oj/eng).

## Records of processing

The GDPR Art. 30 record the operator, as controller, copies into their own. Excubia describes what
the product does; the operator adds their organisation, contact, legal-basis decision and any
transfer outside the EEA that their hosting or alert channels cause.

| Processing activity               | Purpose                                                             | Legal basis (Art. 6)                                | People and data                                                                            | Recipients                                                                   | Retention                                                                                                                                                                                       |
| --------------------------------- | ------------------------------------------------------------------- | --------------------------------------------------- | ------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Accounts and sign-in              | Let staff use the dashboard securely                                | Contract or legitimate interest (operator's choice) | Staff: name, email, username, password hash, 2FA, passkeys, sessions, last sign-in IP      | None                                                                         | Until erasure; sessions as in the table above                                                                                                                                                   |
| Audit trail (`activity_log`)      | Accountability and security investigation                           | Legitimate interest (Art. 6(1)(f))                  | Staff: actions, IP address, user agent                                                     | The remote security log collector, only when the operator enables it         | Data retention setting: 365 days by default, 730 for the security logs, and the newest 10,000 entries of each log, without visitor details once past the longer of the maximum age and 730 days |
| Assignments and alerts            | Route findings and exceptions to the person on them                 | Legitimate interest                                 | Staff: name in alert text and webhook payloads                                             | The alert channels the operator configures (Slack, Telegram, email, webhook) | Alert history retention; webhook payloads 30 days at most                                                                                                                                       |
| API keys                          | Machine access on the person's behalf                               | Contract or legitimate interest                     | Staff: key names, scopes, last use IP and user agent                                       | None                                                                         | Until revoked and erased                                                                                                                                                                        |
| AI client connections (MCP OAuth) | Let staff connect their own AI clients and keep evidence of consent | Contract or legitimate interest (operator's choice) | Staff: connected clients, scopes, decisions, IP address and user agent of the consent page | The AI client the person connects receives what its tools return             | As in the table of personal data above                                                                                                                                                          |
| AI assistant                      | Answer questions about the monitored projects                       | Legitimate interest or consent (operator's choice)  | Staff: questions, answers, conversation organisation and tool decisions                    | The AI provider the operator configures                                      | 60 days of inactivity by default, individual deletion or user erasure                                                                                                                           |
| Personal data export and erasure  | Answer GDPR access, portability and erasure requests                | Legal obligation (Art. 6(1)(c))                     | Staff: everything above                                                                    | The person who asked                                                         | The `personal_data_exported` and `erasure_completed` audit entries follow the audit retention                                                                                                   |

## Privacy by default

Out of the box (Art. 25):

- **Off until the operator turns it on:** the AI assistant, alert channels (Slack,
  Telegram, email, webhook), remote security logging, upload malware scanning, and alert emails
  and the weekly digest for each person (each one opts in from Settings → Profile).
- **Optional fields:** last name, username, passkeys and two-factor authentication.
- **Retention:** the activity log retention setting governs the audit trail. By default the newest
  10,000 entries of each log stay past the maximum age, without their IP address, user agent and sign-in
  identifier once older than both that age and 730 days; set it to 0 to delete by age only; revoked browser sessions,
  password resets and webhook payloads expire on their own (the table above). The operator can
  set `AI_CONVERSATIONS_RETENTION_DAYS` to a positive integer (minimum one day), or
  `null` to disable the assistant purge.
  `php artisan ai-conversations:prune --dry-run` counts expired records before
  the daily purge. The purge runs while the assistant is disabled, too.
- **Assistant history:** owners see conversations from their current organisation. Older
  conversations with no organisation attribution are hidden from the assistant and remain
  subject to export, erasure and retention. The audit trail records actions, conversation
  public IDs and outcomes, with message content and tool arguments excluded from new entries.
  Existing AI audit entries may contain tool arguments until the audit retention period expires.
- **Nothing leaves the server unless configured:** no telemetry; only package names and versions
  go out through `qiick/excubia-core`, and the optional Have I Been Pwned check's 5-character hash prefix.

## Export and erasure

### Export

A signed-in person downloads their own data from **Settings → Profile → Export my data** (the
password is asked again, at most 5 exports an hour). For a person who cannot sign in, the operator
runs `php artisan excubia:export-personal-data <email or public id> > export.json`. Both write one
`personal_data_exported` audit entry (who asked, and `profile` or `cli`), never the content. The
file is the answer; nothing is emailed.

The format is one JSON document, UTF-8, built by `PersonalDataExportService`, the read-only twin
of the erasure: every qiick package exporter gets the same subject keys its eraser gets, and
Excubia adds its own tables.

```json
{"product": "excubia", "exported_at": "<RFC 3339 UTC>", "packages": {
  "access": {…}, "mcp-oauth": {…}, "api-keys": {…}, "oidc": {…}, "outbound": {…}, "http-basics": {…},
  "audit": {…}, "settings": {…},
  "excubia": {"<table>": {"basis": "provided|observed", "rows": [{…}]}}
}}
```

Each store, named after the eraser's store or Excubia's table, has a `basis`, and a row may carry
its own that overrides it:

- **`provided`** is what the person gave (profile fields, alert preferences, pinned projects,
  API key names and scopes, their messages to the assistant). It serves **portability**
  (Art. 20) as well as access.
- **`observed`** is what Excubia recorded about them (sign-ins, sessions, IP addresses, audit
  rows, alerts that name them, assignments). It serves **access** (Art. 15) only. The operator
  decides what to disclose for each request, with the purposes, recipients and retention above.

Every cell of a row is a scalar or `null`. A structured value, such as a setting's `value` and
`metadata`, is JSON text to decode again, and a secret setting is `"value": null` with
`"is_secret": true`.

Left out, and why:

- **Secrets and internal digests:** password hash, two-factor secret and recovery codes, remember
  and session tokens, password reset and API key token hashes, passkey credentials. A secret the
  person set appears only as a presence row (`{"field": "password", "value": null,
  "is_secret": true}`).
- **Other people's data:** a record the person only acted on for somebody else (a finding they
  were assigned or dismissed, an alert mute they set, another owner's API key they created) is a
  reference: which record, what they did, when; never the project's or another person's data.
- **Caches:** never read; their counters and markers are short-lived and listed empty.
- **Raw assistant tool traces and provider metadata:** the export includes chat messages and
  their organisation contexts. Raw traces and metadata may contain credentials or other people's
  data. For cloud AI, the operator handles copies at the configured provider under its retention
  and deletion terms.
- **Internal ids** that mean nothing outside the database, except where Excubia's own pages use
  them (findings, exception groups).

Failed sign-ins are matched by the email or username that was typed, only since the account got that
value: earlier ones may be about a previous holder. Accounts from before the upgrade that added
`email_set_at` and `username_set_at` start at that upgrade. The database keeps these dates with triggers. When its user may not create
them, or creating them was interrupted, the export leaves out all failed sign-ins until
`excubia:upgrade` completes it. The upgrade names a missing privilege.

An export fails as a whole when any part of it fails: a partial document is never handed out.

### Erasure

Deleting a user (Users → Delete, or Profile → Delete account) runs the resumable erasure of the
qiick fleet [erasure standard](agents/erasure.md) through `ErasureOrchestratorService`:

0. In one transaction under the user's row lock, after the last-super-admin check: the
   `erasure_requests` row with the encrypted snapshot is written, and the person is locked out
   (inactive, unusable password, active and revoked session records deleted, principal erased so every API key stops).
   Before erasing API keys, the orchestrator erases the person's MCP OAuth tokens,
   authorization codes and replay records through the package. It anonymises retained
   consent evidence and keeps it until its retention date. The credential itself stays
   in the existing API key store and is made inert in the next step.

1. API keys (`ApiKeysEraser`, `anonymise`): every owned key is revoked and made inert (new UUID,
   token material replaced, free text, usage and restrictions cleared); attribution on other keys
   is cleared when the person created or revoked the key. Only those linked keys have public UUIDs,
   verified email addresses and recorded IP addresses redacted from their free text.
2. SSO identities and logout state (`OidcEraser`, `delete`).
3. Webhook deliveries (`OutboundEraser`, `delete`): pending ones about the person are cancelled,
   payloads dropped.
4. Idempotency records (`HttpBasicsEraser`, `delete`; none while they live in the cache store).
   They are deleted in batches that commit one by one: after a failure the finished batches stay
   deleted, and the retry continues with the rest.
5. Activity log (`AuditEraser`, `anonymise`, qiick/laravel-audit): every row the person, their
   principal or their keys caused or are about is kept as evidence; personal keys, the request
   IP and user agent, and matched personal values become the constant tombstone `erased`. The app
   supplies only the person's public UUIDs, verified email and recorded IP for free-text matching.
   Names and usernames are cleared from personal fields. Mentions in other free text may remain.
   The audit package also recognises emails and phone numbers in personal activity context.
6. Settings (`SettingsEraser`, `delete`, qiick/laravel-settings): every user-scoped settings row
   for the person. Excubia's product settings are instance-scoped today; the step stays ready.
7. Excubia's own data: assistant chats, messages, organisation contexts and approvals are
   deleted across every organisation, including legacy history. Passkeys, the user's reset token
   and notifications are deleted;
   `[erased]` replaces what only Excubia knows in the activity log (old values of their own model
   events, `last_login_ip` included, and anonymous failed sign-ins whose typed email matches
   the account's verified email after the account acquired that address). The product records
   these activity changes through the audit erasure API. The product also clears
   alerts that name them, found by their public id (history, other users' notifications; a
   queued message redacts the name when it runs, on any queue; failed alert jobs are deleted).
8. Access: the user row becomes an anonymised, soft-deleted tombstone (`deleted+<public id>@…`,
   `deleted_<public id>`, every personal column cleared, locale and timezone reset); the principal stays erased with an
   anonymised name.
9. Close: one `erasure_completed` audit entry (case id and counts, no personal data), then the
   case is `completed` and its snapshot and user link are dropped.

Only one executor advances a case: a claim with a 15-minute lease, and every step runs in the
transaction that locks the case and checks the claim, together with its checkpoint, so an
executor that lost the case neither runs a step nor writes. A step is `done` only after its
commit and its after-commit work (cache entries forgotten); a step left `committed` by a crash
runs again. Alert texts cut the summary, never the assignee's name, and an alert, a queued
message or a webhook naming a person reads their row under a shared lock first, so the erasure
either waits for it or it sees the person erased. Once step 0 commits, a write that a request authorised earlier (profile, a new API key, an admin's update, the usage
stamp of a key) is refused or skipped. A step that fails leaves the case `failed` with a
code and logs only the case id, the step and the exception class; `excubia:resume-erasures` (hourly, also
`--dry-run`) replays the steps not done, from the snapshot. A snapshot that no longer decrypts (a
changed `APP_KEY`) is marked `snapshot_unreadable`, logged as an error and listed by every run of
the command, which then fails; it needs an admin.

#### Deviation from the standard: a tombstone instead of a hard delete

The standard's step 5 runs `AccessEraser` and then `forceDelete()`s the user. Excubia keeps the
user row as an anonymised, soft-deleted tombstone and marks the principal erased
(`PrincipalDirectory::markErased()`) instead, and erases API keys in `anonymise` mode. Reasons:

- **Audit integrity.** Activity rows, revoked API keys, assignments and group history reference
  the user and the principal. A hard delete would cascade or orphan them; the trail must stay
  readable ("deleted user"), only without the person's data (conformance check C17).
- **RESTRICT foreign keys.** `api_keys.owner_id` and `api_keys.owner_principal_id` are
  `RESTRICT`, so a key outlives its owner as evidence; the tombstone and the erased principal are
  what they point at, and neither can authenticate again.

The tombstone holds no personal data: every personal column is replaced or cleared, and the email
and username become unique values derived from the public id, so the person can be invited again.

#### Not covered by the erasure

- Backups and logs keep their own retention; restore drills must not bring an erased person back.
- When remote security logging is enabled, the operator handles access and erasure requests for the collector using its separate administrative credentials.
- Alert texts already sent to Slack, Telegram or email stay with those services.
- There is no legal hold or restriction (Art. 18) switch yet; answering within one month is the
  operator's duty.

## Telemetry

None. Excubia sends no usage data to its authors. The package lookups of `qiick/excubia-core` carry only package names and versions.
