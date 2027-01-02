### Changed

- Bumps `qiick/excubia-core` to 1.0.0-rc.10, `qiick/laravel-api-keys` to 1.0.0-rc.13, `qiick/laravel-outbound` to 1.0.0-rc.11, `qiick/laravel-http-basics` to 1.0.0-rc.11 and `qiick/laravel-mcp-oauth` to 1.0.0-rc.15.
- **Webhook delivery.** An alert webhook endpoint that times out is paused with backoff (30 seconds, doubling to 32 minutes) instead of being tried again on every worker run.

### Security

- **Diagnostics.** API key results, outbound requests, webhook models, idempotency records and the MCP consent page no longer expose secrets through serialization, JSON or debug dumps, and MCP OAuth failure reports redact messages, SQL and trace arguments.

### Upgrade notes

- Outbound adds two columns to `webhook_endpoints`; run `excubia:upgrade` before the new release takes traffic. See [UPGRADING.md](UPGRADING.md#qiick-package-release-candidates-of-2027-01-02).
