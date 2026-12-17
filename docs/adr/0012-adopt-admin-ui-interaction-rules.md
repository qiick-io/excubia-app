# 0012 Adopt admin UI interaction rules

## Status

Accepted

## Date

2026-12-16

## Context

App-ui [ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md) / [#474](https://github.com/qiick-io/app-ui/pull/474) records the approved Externa UI audit rules. Excubia still had hand-rolled drawer footers, bare Create/Save labels, Connected apps tabs without URLs, and permanent project delete without typed confirmation.

## Decision

Adopt the remaining Excubia gaps from the phase-2 brief:

- Project and Users drawers use shared `FormFooterActions` with verb + object submit copy, a required-fields hint, and visible Name / field markers.
- Connected apps personal/admin tabs are URL-backed (`?tab=admin`), Space activates the link, and Settings → Profile is the parent breadcrumb.
- Permanent project and group force-delete require typing the name, compared literally on the server (no TrimStrings) after authorization and perimeter resolution.
- Destructive failures keep the dialog open (validation, HTTP and network) via the shared `ConfirmDestructiveDialog` `error` prop from app-ui [#477](https://github.com/qiick-io/app-ui/pull/477); callers block dismiss while confirming.
- Flash toasts carry a per-delivery `id` remembered for the app lifetime; routine Appearance, Profile, General, Localization, Sidebar, Integrations, Authentication & security and AI Prices saves keep inline Saved only (legacy flash keys and distinct operation toasts remain).

## Alternatives rejected

Keeping local Cancel/Save button rows would diverge from the shared footer accessibility order. Local-only Connected apps tabs would break share and history. One-click permanent project delete would skip the typed-name safeguard.

## Consequences

Screen-level adoption only. Slug preview, themed outline actions, row navigation and API key copy stay on their existing PRs. No permission behaviour changes. This repository deploys to production on merge.

## Links

- [App UI #474 / ADR 0021](https://github.com/qiick-io/app-ui/pull/474)
- [Excubia #761](https://github.com/qiick-io/excubia-app/pull/761)
