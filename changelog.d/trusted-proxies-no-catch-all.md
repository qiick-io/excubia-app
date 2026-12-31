### Security

- **Trusted proxies.** Excubia refuses to boot when `TRUSTED_PROXIES` holds a catch-all entry (`*`, `**`, `0.0.0.0/0` or `::/0`), with an error naming the entry. List the addresses of your reverse proxies instead, or leave the setting empty on Laravel Cloud and without a proxy. See `UPGRADING.md`.
