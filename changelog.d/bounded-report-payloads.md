### Changed

- **MCP and assistant report tools.** `get-latest-report` returns at most 100 findings, or about 100 KB of them, per call. It gives the total in `findingCount` and takes an `offset`: pass `nextOffset` to read on. `compare-reports` has the same limits for each list, with `newCount`, `resolvedCount` and `isTruncated`. Texts longer than 2,000 characters are cut.

### Fixed

- **Project overview.** The page loads only the findings it lists. A report with 2,100 findings sent 1.2 MB on every visit.
