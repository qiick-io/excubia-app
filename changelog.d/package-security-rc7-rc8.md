### Security

- **API keys.** An IP allowlist entry that covers the whole IPv4-mapped block, such as `::ffff:0:0/96`, no longer allows every IPv4 address: the key is refused. Requires `qiick/laravel-api-keys` 1.0.0-rc.7, which fixes GHSA-q7j7-787f-6jrg.
- **MCP OAuth.** `prompt=none` returns its error to the client only when the signed-in user has an active grant for that client. Other requests get HTTP 400 `interaction_required` in Excubia. Requires `qiick/laravel-mcp-oauth` 1.0.0-rc.8, which fixes GHSA-hfwj-wjw8-8w2w.
- **Dependencies.** `spomky-labs/pki-framework` 1.6.5 fixes GHSA-p4fv-3wh4-fgcj: a crafted certificate chain could take seconds to check.

### Upgrade notes

- No migration. Before you deploy, look for keys whose stored allowlist has an IPv4-mapped `/96` entry: they stop working. See [UPGRADING](UPGRADING.md#qiick-package-security-releases-of-2026-12-23).
