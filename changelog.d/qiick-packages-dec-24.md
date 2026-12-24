### Security

- **SSO account linking.** `qiick/laravel-oidc` 1.0.0-rc.6 fixes GHSA-mx9r-g2h5-v4qc: SSO links to an existing account only when that account has a verified email. Excubia already required this.
- **Stored secrets.** Settings secrets in the formats of the `laravel-settings` betas are no longer read, because a value copied into the row could not be told apart from a real one.

### Changed

- **Qiick packages.** Requires the releases of 2026-12-24 of `laravel-access`, `laravel-api-keys`, `laravel-audit`, `laravel-mcp-oauth`, `laravel-oidc` and `laravel-settings`.

### Upgrade notes

- **Run `php artisan settings:verify` before you deploy**, on the version you have now. Then plan for a table copy of `activity_log` on MySQL and MariaDB. See [UPGRADING](UPGRADING.md#qiick-package-release-candidates-of-2026-12-24).
