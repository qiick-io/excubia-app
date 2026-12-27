### Changed

- **Push API.** The push endpoints moved to `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions`, and the OpenAPI document to `/api/v1/openapi.json` ([docs/API.md](docs/API.md), [ADR 0014](docs/adr/0014-push-api-under-v1.md)).

### Deprecated

- **Unversioned push paths.** `/api/reports`, `/api/runtime`, `/api/exceptions` and `/api/openapi.json` keep working as aliases until Excubia 2.0. Their answers carry a `Deprecation` header (RFC 9745) and a `Link` to the `/api/v1` path ([docs/API.md](docs/API.md#deprecated-unversioned-paths)).

### Upgrade notes

- Nothing to change on upgrade: existing excubia-core installs keep pushing to the unversioned paths. Move them to a core release that pushes to `/api/v1` before Excubia 2.0. An edge proxy or firewall that allows only the old paths must also allow `/api/v1/*`.
