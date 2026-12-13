# Known accessibility issues

The 4 December 2026 audit of Excubia 0.1.0-beta.1 identified the gaps below. The [Accessibility Conformance Report](./acr-vpat-int.md) records the audit scope and the follow-up verification on `develop`.

## Open in Excubia

| ID    | Severity | Gap                                                                                              | Status                                                                                                                                                                             |
| ----- | -------- | ------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| KI-04 | Low      | Appearance has no in-app text-size setting or alternate reading font. Browser zoom is available. | The shared text preferences are proposed in [app-ui #358](https://github.com/qiick-io/app-ui/pull/358). Product adoption and reflow verification at 320 CSS pixels remain pending. |

## Resolved on develop

### KI-01 · Keyboard scrolling in page content

**Serious · WCAG 2.1.1 and 4.1.2.** An overflowing `PageLayout` body is now a named region with a visible keyboard focus indicator. The Licenses smoke test opens a short viewport in light and dark, tabs into the region by its exact accessible name, and scrolls it with Page Down. The authenticated smoke also checks dashboard, fleet and project page layouts. The shared component change is in [app-ui #358](https://github.com/qiick-io/app-ui/pull/358).

### KI-03 · Focus return for controlled overlays

**Serious · WCAG 2.4.3 and 2.1.1.** Escape returns focus to the keyboard help or command palette opener, the notifications bell, the project action that opened confirmation, or the two-factor setup control. The server-flashed push-token dialog returns to the main content after the creation or rotation flow. The light and dark browser checks verify exact dialog and control names, keyboard dismissal and focus return. They also cover the accessible setup-key, copy and verification controls and the shared dialog and sheet close targets. [Excubia #456](https://github.com/qiick-io/excubia-app/issues/456) · [app-ui #358](https://github.com/qiick-io/app-ui/pull/358)

The two-factor setup dialog opens once the QR code and setup key are available. Choose **Enable 2FA** again after cancelling or if setup could not load. If password confirmation expires, confirm your password and then select **Enable 2FA** on the Security page.

### KI-02 · Project colour field labels

**Moderate · WCAG 1.3.1, 3.3.2 and 4.1.2.** Both hex inputs reference their visible labels. The adjacent swatches have distinct, translated picker names. The light and dark smoke tests assert the exact text field names and keyboard access.

## Already mitigated (not open gaps)

- Skip link, single `main#main-content`, labelled main nav: `resources/js/components/skip-to-content.tsx`, `resources/js/layouts/app/app-sidebar-layout.tsx`.
- Focus after Inertia navigation: `resources/js/hooks/use-focus-after-navigation.ts` / `focus-after-navigation.tsx`.
- Live announcements: `resources/js/lib/live-announcer.ts`, toasts via `@/lib/toast`, settings save bar, sidebar reorder status.
- Chart text alternative: `resources/js/components/charts/chart-data-table.tsx` used by time-series and entity bar charts.
- Sidebar module Move up / Move down (WCAG 2.5.7): `resources/js/pages/settings/appearance/sidebar.tsx`; browser coverage in `SidebarModuleOrderBrowserTest` (#537).
- Chart drag-zoom alternative: custom time range (`TimeRangeBrowserTest`, #248).
- Assistant drawer labelled Close on full-width mobile + `useReturnFocus` (`ai-assistant-panel.tsx`; part of #456).
- Table / card scroll regions: `useScrollRegion` on `TablePanel`, table wrappers, and card table scroll.

## Audit evidence

[`A11ySmokeBrowserTest.php`](../../tests/Browser/A11ySmokeBrowserTest.php) runs axe against the affected pages and open overlays in light and dark. It fails on serious or critical violations. The [WCAG 2.2 verification notes](../accessibility.md) list the accompanying browser tests and shared checks.
