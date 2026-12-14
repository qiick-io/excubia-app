# 0002 Split into `excubia-core` and `excubia-app`

## Status

Accepted

## Date

2026-11-01

## Context

Excubia needed a clear boundary between the installable checks engine that runs inside a monitored Laravel app and an optional dashboard that aggregates health across projects. A separate telemetry-only probe repository was also on the early sketch.

## Decision

Split into two public repositories:

- `qiick-io/excubia-core`: Composer package `qiick/excubia-core` with the `excubia` CLI and checks engine; live monitoring is opt-in through package config.
- `qiick-io/excubia-app`: optional open-source self-hosted Laravel app that shows metrics and a dashboard across projects, built on `excubia-core`.

Drop a separate probe repository; that role moves into opt-in monitoring inside `excubia-core`. Both README headers use the title "Excubia" with distinct subtitles.

## Alternatives considered

- Single monorepo for package and dashboard: rejected; package consumers should not pull the dashboard app, and the app should depend on a versioned package.
- Keep a separate probe repository: rejected; duplicate runtime path and naming surface.

## Consequences

Push contracts and scrubbing live in the package; the app owns ingest, storage, alerts and UI. Versioning and compatibility are documented between the two repos.

## Links

- [qiick-io/excubia-core](https://github.com/qiick-io/excubia-core)
- [qiick-io/excubia-app](https://github.com/qiick-io/excubia-app)
