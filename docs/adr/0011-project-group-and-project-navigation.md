# 0011 Project group and project navigation

## Status

Accepted

## Date

2026-12-16

## Context

Project group rows opened editing while the group’s projects were only shown as badges. Project rows used separate click and link handlers.

## Decision

Open a group’s scoped project list from the group row and use the breadcrumb to return to Project groups. Open the project’s existing views from its row. Keep Edit in each row menu.

## Alternatives considered

Link to the global project list. A mutable filter would not keep the group scope fixed as a user searches and pages.

## Consequences

The group route reuses the project list and applies its visibility checks together with the project-group permission. Creating a project still takes place on the main Projects list.

## Links

- [Fleet decision and implementation](https://github.com/qiick-io/app-ui/pull/473)
- [Product implementation](https://github.com/qiick-io/excubia-app/pulls?q=is%3Apr+head%3Afix%2Flist-page-row-navigation)
