### Changed

- Bumps `qiick/excubia-core` to 1.0.0-rc.9, `qiick/laravel-access` to 1.0.0-rc.15, `qiick/laravel-oidc` to 1.0.0-rc.14, `qiick/laravel-api-keys` to 1.0.0-rc.12, `qiick/laravel-outbound` to 1.0.0-rc.9, `qiick/laravel-audit` to 1.0.0-rc.17, `qiick/laravel-http-basics` to 1.0.0-rc.10, `qiick/laravel-settings` to 1.0.0-rc.9 and `qiick/laravel-mcp-oauth` to 1.0.0-rc.12.
- **Upgrade.** `excubia:upgrade` finishes when `audit:verify` reports only audit chain initialisations awaiting review (exit `2`), and prints the acknowledgement command for each one.

### Security

- **Account recovery.** A password reset by email link and a factor restored after a recovery-code sign-in now revoke the person's own API keys and connected MCP apps and end their other sign-ins, in the same transaction as the recovery. Keys are recorded with the revocation reason `security`.
- **Dependencies.** Bumps `spomky-labs/cbor-php` to 3.5.2 ([GHSA-g5f9-xc77-6mhq](https://github.com/Spomky-Labs/cbor-php/security/advisories/GHSA-g5f9-xc77-6mhq)).

### Upgrade notes

- Outbound adds the `webhook_worker_time` table; run `excubia:upgrade` before restarting the workers. After the deploy, run `php artisan audit:verify --json` and acknowledge each listed initialisation as described in [UPGRADING.md](UPGRADING.md#qiick-package-release-candidates-of-2026-12-31).
