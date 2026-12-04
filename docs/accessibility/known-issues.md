# Known accessibility issues

Gaps found during the VPAT® 2.5 INT Accessibility Conformance Report for Excubia 0.1.0-beta.1 (audit of 4 December 2026). Severity: **Critical** (blocks primary task for AT or keyboard users), **Serious** (major barrier on a common path), **Moderate** (workaround exists or limited surface), **Low** (edge / preference gap).

See [acr-vpat-int.md](./acr-vpat-int.md) for the full conformance report. Do not treat a green axe smoke on shell routes as coverage of every overflowing `scrollContent` layout or every controlled overlay.

| ID | Severity | Where | Gap | Criteria | Evidence | Suggested fix |
| -- | -------- | ----- | --- | -------- | -------- | ------------- |
| KI-01 | Serious | Project Licenses (and other `PageLayout scrollContent` surfaces) | Scroll container `overflow-y-auto` is not keyboard-focusable while content overflows | WCAG 2.1.1, 4.1.2 | axe `scrollable-region-focusable` on `/projects/shop/licenses` light+dark (Chrome + axe-core); `resources/js/components/layout/page-layout.tsx:71`–`78`; used from `resources/js/pages/projects/show.tsx:239`, dashboard, fleet, schedule, alerts | Wire `useScrollRegion` (same as `TablePanel`) on the `scrollContent` div with a translated region name, so overflowing panels enter the tab order. |
| KI-02 | Moderate | Settings → Appearance · project colour | Light hex `InputGroupInput` has no accessible name; `FieldLabel htmlFor` points at the native `type="color"` swatch only. Dark hex already sets `aria-label`. | WCAG 1.3.1, 4.1.2, 3.3.2 | Code review; `resources/js/pages/settings/appearance.tsx:189`–`236` vs dark `aria-label` at `:281`–`283` | Add `aria-label` (or `aria-labelledby`) on the light hex text input to match the dark field. |
| KI-03 | Serious | Controlled overlays (2FA setup, push-token dialog, notifications drawer, keyboard help, command palette, shared destructive confirm) | Some overlays open without a Radix trigger / stable return target, so focus can fall to `body` on close | WCAG 2.4.3, 2.1.1 | Issue [#456](https://github.com/qiick-io/excubia-app/issues/456); `useReturnFocus` already used on assistant / some dialogs; drawer note in `resources/js/components/ui/drawer.tsx` | Give each overlay a `DialogTrigger` / `DrawerTrigger` or a stable focus destination; prefer a registry-level restore-focus option (app-ui). |
| KI-04 | Low | Product-wide | No user-controlled font size / dyslexia-oriented font preference yet | WCAG 1.4.4 (browser zoom Supports; in-app preference missing) | Appearance settings cover theme/branding only (`resources/js/pages/settings/appearance.tsx`) | Ship appearance preferences for text size / font and verify reflow at 400% / ~320 CSS px. |

## Already mitigated (not open gaps)

- Skip link, single `main#main-content`, labelled main nav: `resources/js/components/skip-to-content.tsx`, `resources/js/layouts/app/app-sidebar-layout.tsx`.
- Focus after Inertia navigation: `resources/js/hooks/use-focus-after-navigation.ts` / `focus-after-navigation.tsx`.
- Live announcements: `resources/js/lib/live-announcer.ts`, toasts via `@/lib/toast`, settings save bar, sidebar reorder status.
- Chart text alternative: `resources/js/components/charts/chart-data-table.tsx` used by time-series and entity bar charts.
- Sidebar module Move up / Move down (WCAG 2.5.7): `resources/js/pages/settings/appearance/sidebar.tsx`; browser coverage in `SidebarModuleOrderBrowserTest` (#537).
- Chart drag-zoom alternative: custom time range (`TimeRangeBrowserTest`, #248).
- Assistant drawer labelled Close on full-width mobile + `useReturnFocus` (`ai-assistant-panel.tsx`; part of #456).
- Table / card scroll regions: `useScrollRegion` on `TablePanel`, table wrappers, and card table scroll.

## Audit artefacts

- Pest Browser axe smoke (critical/serious) and WCAG 2.2 flows: `tests/Browser/A11ySmokeBrowserTest.php`, `tests/Browser/Wcag22BrowserTest.php`, `tests/Browser/TimeRangeBrowserTest.php`, `tests/Browser/SidebarModuleOrderBrowserTest.php` — documented in [accessibility.md](../accessibility.md).
- Ad-hoc Playwright (Chrome) + axe-core (WCAG 2.x A/AA tags) on login, `/`, dashboard, projects, project tabs, fleet, settings (including roles, permissions, jobs, API keys, security, browser sessions), users, groups, project groups, and activity log in light and dark: only Licenses reported violations (`scrollable-region-focusable` → KI-01). Roles/permissions/jobs live under `/settings/…`.
