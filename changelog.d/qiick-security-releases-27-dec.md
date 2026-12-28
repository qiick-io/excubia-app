### Security

- **Dependencies.** Updated Laravel Access to v1.0.0-rc.10 (GHSA-7rvv-w5rp-w6m2), MCP OAuth to v1.0.0-rc.11 (GHSA-h4cv-jrq6-fh72), Laravel Audit to v1.0.0-rc.16 (GHSA-c6mc-4387-6jgj) and Outbound to v1.0.0-rc.7 (GHSA-m74w-v24f-9vjr).

### Changed

- **Activity purge.** When the daily purge has to skip a damaged audit chain, it now purges the healthy ones, records the run as unsuccessful and fails so the scheduler reports it.
- **Upgrade command.** `excubia:upgrade` finishes when the only audit findings are historical gaps that await review, and prints the review step.
- **Settings change log.** Whether a secret was submitted is now recorded as `secret_update_present`.

### Upgrade notes

- Run `php artisan excubia:upgrade --force` with the queue workers and scheduler paused. It adds the `webhook_encryption_conversions` and `audit_chain_evidence` tables and the `activity_log.retention_digest` column. Run `audit:verify --json` on the old version first and keep a snapshot. The upgrade then verifies the audit chain itself. It stops on a break. For gaps left by earlier purges, it finishes and prints a review step: compare each gap with the snapshot, acknowledge it with a reason and a reviewer, then run `audit:verify --json` again. Webhook sends now need `proc_open` and the PHP CLI on the worker's `PATH`. Reapply any MCP OAuth redirect host blocks you added yourself. See [UPGRADING.md](UPGRADING.md#qiick-package-security-releases-of-2026-12-27).
