# 0004 Excubia Core and App Split

## Status
Accepted

## Context
qiick Excubia (roadmap Step 1, Laravel Health Check) was planned as one repo, `qiick-io/excubia-core`, plus a separate telemetry client `qiick-io/excubia-probe` for Phase B. The GitHub READMEs also needed a header card like Externa's.

## Decision
- Excubia is split into two repos:
  - **`qiick-io/excubia-core`**: the installable Composer package `qiick/excubia-core`. It contains the `excubia` CLI and the checks engine. Live monitoring is opt-in through the package config.
  - **`qiick-io/excubia-app`**: an optional, open-source, self-hosted Laravel app that shows metrics and a dashboard across projects. It is built on `excubia-core` and will later be offered on qiick Cloud.
- There is no separate `excubia-probe` any more. The runtime telemetry it was planned for is the opt-in monitoring in `excubia-core`.
- Both repos get a README header card in the Externa design, with the Excubia mark and Vigil Blue.

## Alternatives Considered
- Single repo with probe: rejected as the split better separates concerns (CLI/checks engine vs. dashboard app)
- Separate `excubia-probe`: rejected as its role moves into excubia-core's opt-in monitoring

## Consequences
- Clear separation: core package (CLI + checks) vs. optional dashboard app
- excubia-probe dropped; telemetry integrated into core
- README headers consistent with Externa family design
- Subtitles: core "Health checks for Laravel apps, from the command line"; app "Self-hosted health dashboard built on Laravel"

## Links
- Refines: 0003 Foruli capsa in beech and Excubia refit (repo names)
- Documented in: Excubia Brand
- Updates: qiick Fleet Matrix and Zero-Snowflake Fleet Ops