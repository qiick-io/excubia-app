### Changed

- **MCP project list.** Projects are returned in name order, up to 25 at a time. Pass `nextAfter` as `after` to get the next page.
- **MCP finding search.** The search checks up to 100 projects and 250 reports. It marks results as truncated when a limit prevents it from finishing.

### Fixed

- **Runtime summaries.** The sampling check skips telemetry that the summary has already read.
- **Schedule summaries.** Run outcomes are aggregated in task order to avoid a temporary table on MySQL.
