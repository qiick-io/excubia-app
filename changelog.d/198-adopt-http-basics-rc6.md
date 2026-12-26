### Changed

- Require `qiick/laravel-http-basics` 1.0.0-rc.6. When the cache cannot return the stored answer of a push with an idempotency key, a retry answers `409` and the push is not processed twice.

### Upgrade notes

- No migration. Remove the trailing dot from any host in `HTTP_BASICS_OUTBOUND_HOSTS`, or the app does not start. See the [upgrade notes](UPGRADING.md#api-keys-audit-and-settings).
