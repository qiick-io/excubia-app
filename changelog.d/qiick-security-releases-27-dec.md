### Security

- **Dependencies.** Updated Laravel Access to v1.0.0-rc.10 (GHSA-7rvv-w5rp-w6m2), MCP OAuth to v1.0.0-rc.11 (GHSA-h4cv-jrq6-fh72) and Outbound to v1.0.0-rc.7 (GHSA-m74w-v24f-9vjr).

### Upgrade notes

- Run `php artisan excubia:upgrade --force` with the queue workers paused: it adds the `webhook_encryption_conversions` table. Webhook sends now need `proc_open` and the PHP CLI on the worker's `PATH`. Reapply any MCP OAuth redirect host blocks you added yourself. See [UPGRADING.md](UPGRADING.md#qiick-package-security-releases-of-2026-12-27).
