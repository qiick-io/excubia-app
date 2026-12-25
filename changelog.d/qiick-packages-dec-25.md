### Security

- **Alert webhooks and outbound requests.** `qiick/laravel-outbound` 1.0.0-rc.5 fixes GHSA-47xv-f877-7fwf: the start of a large error response from another server no longer reaches the application log.
- **SSO sessions.** Turning SSO off now signs out everyone who signed in through SSO on their next request. The settings page says so. Requires `qiick/laravel-oidc` 1.0.0-rc.8.

### Changed

- **Activity log on MySQL and MariaDB.** `activity_log.description` becomes `MEDIUMTEXT`, so a description longer than 65,535 bytes is stored. Requires `qiick/laravel-audit` 1.0.0-rc.11.

### Upgrade notes

- **Clear the configuration cache before you deploy**, and on MySQL and MariaDB deploy in a quiet period if the activity log is large. See [UPGRADING](UPGRADING.md#qiick-package-release-candidates-of-2026-12-25).
