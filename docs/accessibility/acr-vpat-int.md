# qiick Accessibility Conformance Report

International Edition (Based on VPAT® Version 2.5)

“Voluntary Product Accessibility Template” and “VPAT” are registered service marks of the Information Technology Industry Council (ITI).

| Field | Value |
| --- | --- |
| **Name of Product/Version** | Excubia (qiick-io/excubia-app) 0.1.0-beta.1 |
| **Report Date** | 4 December 2026 |
| **Product Description** | Self-hosted multi-project health dashboard for Excubia (Laravel + Inertia/React): project registration, check reports from `qiick/excubia-core`, fleet views, exceptions/findings inboxes, runtime and AI usage, alerts, users/roles/groups, API keys, optional AI assistant, and account/project settings. |
| **Contact Information** | Accessibility barriers: open a GitHub issue on [qiick-io/excubia-app](https://github.com/qiick-io/excubia-app) with the `documentation` or `bug` label, or use the private channel in `SECURITY.md` when personal data is involved. |
| **Notes** | Scope is the Excubia **admin UI** and authenticated/public shell routes of this repository as shipped at version 0.1.0-beta.1 on branch `develop` (commit `6d28f78d`). Operators’ own project content, custom brand colours that fail contrast, third-party OIDC UIs, and MCP/API clients are out of scope. AAA is not evaluated. Companion gap list: [known-issues.md](./known-issues.md). Related operator-facing material: [accessibility.md](../accessibility.md) (WCAG 2.2 AA verification notes). |
| **Evaluation Methods Used** | (1) Automated axe-core via Pest Browser (`tests/Browser/A11ySmokeBrowserTest.php`, `Wcag22BrowserTest.php`, sidebar/time-range browser tests) failing on critical/serious and covering WCAG 2.2 flows. (2) Ad-hoc Playwright (Chrome channel) + axe-core WCAG 2.x A/AA tags on login, `/`, dashboard, projects, project tabs (overview, findings, licenses, runtime, AI, exceptions, schedule, alerts), fleet (+ advisories, EOL), settings (profile, appearance, sidebar, project, integrations, AI, AI prices, system, performance, security, browser sessions, API keys, roles, permissions, jobs), users, groups, project groups, and activity log — in light and dark. (3) Keyboard- and screen-reader-relevant code review (skip link, landmarks, live regions, labelled icon controls, `useScrollRegion` / `PageLayout scrollContent`, chart text alternatives, drag alternatives, overlay focus return). Full VoiceOver/NVDA pass of every screen was not re-run for this ACR. |

## Applicable Standards/Guidelines

| Standard/Guideline | Included In Report |
| --- | --- |
| Web Content Accessibility Guidelines 2.0 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.1 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.2 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Revised Section 508 standards published January 18, 2017 and corrected January 22, 2018 | Yes |
| EN 301 549 Accessibility requirements for ICT products and services – V3.1.1 (2019-11) AND V3.2.1 (2021-03) | Yes (chapters 9–12) |

## Terms

The terms used in the Conformance Level information are defined as follows:

- **Supports**: The functionality of the product has at least one method that meets the criterion without known defects or meets with equivalent facilitation.
- **Partially Supports**: Some functionality of the product does not meet the criterion.
- **Does Not Support**: The majority of product functionality does not meet the criterion.
- **Not Applicable**: The criterion is not relevant to the product.
- **Not Evaluated**: The product has not been evaluated against the criterion. This can only be used in WCAG Level AAA criteria.

---

## WCAG 2.x Report

Tables cover WCAG 2.0, 2.1, and 2.2 success criteria at Levels A and AA. Criteria marked “2.1 and 2.2” or “2.2 only” apply when that version is in scope.

### Table 1: Success Criteria, Level A

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.1.1 Non-text Content** | Supports | Decorative icons use `aria-hidden`. Time-series and entity bar charts expose Recharts `accessibilityLayer` and an `sr-only` `ChartDataTable` (`resources/js/components/charts/chart-data-table.tsx`). Decorative sparklines set `accessibilityLayer={false}` inside `aria-hidden`. |
| **1.2.1 Audio-only and Video-only (Prerecorded)** | Not Applicable | Product UI does not ship prerecorded audio-only or video-only media. |
| **1.2.2 Captions (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.2.3 Audio Description or Media Alternative (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.3.1 Info and Relationships** | Partially Supports | Shell forms, filter bars, and admin tables use labels, headers, and field wrappers. Appearance light hex colour text input is not programmatically tied to the field label (the `htmlFor` targets the native colour swatch only) ([KI-02](./known-issues.md)). |
| **1.3.2 Meaningful Sequence** | Supports | Document order matches reading order in shell layouts; skip link targets `#main-content` (`skip-to-content.tsx`). |
| **1.3.3 Sensory Characteristics** | Supports | Instructions do not rely on shape, size, or location alone; status uses text and semantic tokens. |
| **1.4.1 Use of Color** | Supports | Severity/status badges and alerts combine colour with text; nav active state uses non-colour cues. |
| **1.4.2 Audio Control** | Not Applicable | No auto-playing audio. |
| **2.1.1 Keyboard** | Partially Supports | Primary admin flows are keyboard operable (axe smoke + WCAG 2.2 browser tests). `PageLayout` with `scrollContent` creates an overflowing scroll region without making it focusable ([KI-01](./known-issues.md)). Some overlays still lack a reliable focus return path ([KI-03](./known-issues.md), #456). |
| **2.1.2 No Keyboard Trap** | Supports | Dialogs, sheets, menus, and drawers dismiss with Escape; assistant drawer uses `DrawerClose` and `useReturnFocus`. |
| **2.1.4 Character Key Shortcuts** (2.1 and 2.2) | Supports | Product shortcuts use modifiers or open a help dialog (`?`); no single-character shortcuts that activate without modifiers in product chrome. |
| **2.2.1 Timing Adjustable** | Supports | No short session timeouts that cannot be extended for essential reading/input beyond platform auth. |
| **2.2.2 Pause, Stop, Hide** | Supports | No essential moving content without control; reduce-motion / theme preferences are respected in CSS. |
| **2.3.1 Three Flashes or Below Threshold** | Supports | UI does not flash. |
| **2.4.1 Bypass Blocks** | Supports | Skip to content is first focusable control (`skip-to-content.tsx`; layouts `app-sidebar-layout.tsx`, `auth-simple-layout.tsx`). |
| **2.4.2 Page Titled** | Supports | Inertia pages set document titles via app head conventions. |
| **2.4.3 Focus Order** | Partially Supports | Focus moves to `#main-content` after navigation (`use-focus-after-navigation`); Radix overlays generally restore focus. Remaining controlled overlays without a trigger can leave focus on `body` on close ([KI-03](./known-issues.md)). |
| **2.4.4 Link Purpose (In Context)** | Supports | Icon-only controls use translated `aria-label` / `a11y.*` keys. |
| **2.5.1 Pointer Gestures** (2.1 and 2.2) | Supports | No multipoint or path-based gestures required. |
| **2.5.2 Pointer Cancellation** (2.1 and 2.2) | Supports | Standard click/tap activation on controls. |
| **2.5.3 Label in Name** (2.1 and 2.2) | Supports | Visible text matches accessible names on audited controls; axe `button-name` / label rules clean on the sampled screens. |
| **2.5.4 Motion Actuation** (2.1 and 2.2) | Not Applicable | No device-motion actuation. |
| **3.1.1 Language of Page** | Supports | `<html lang>` follows UI locale (`en` / `it` / `de`). |
| **3.2.1 On Focus** | Supports | Focus does not trigger unexpected context changes. |
| **3.2.2 On Input** | Supports | Changing inputs does not unexpectedly change context without user action. |
| **3.2.6 Consistent Help** (2.2 only) | Supports | Keyboard help opens with the same command on dashboard and profile (`Wcag22BrowserTest`). |
| **3.3.1 Error Identification** | Supports | Validation surfaces `aria-invalid` / field errors on auth and settings forms. |
| **3.3.2 Labels or Instructions** | Partially Supports | Shell and most fields labelled. Appearance light hex text input naming gap: [KI-02](./known-issues.md). |
| **3.3.7 Redundant Entry** (2.2 only) | Supports | Password-reset reuses email from the link (`Wcag22BrowserTest`); 2FA does not re-ask username/password. |
| **4.1.1 Parsing** | Supports | WCAG 2.2 notes parsing obsolete for modern browsers; markup is well-formed React/HTML. |
| **4.1.2 Name, Role, Value** | Partially Supports | Landmarks and native controls support name/role/value. Gaps: unfocusable scroll region on `scrollContent` layouts ([KI-01](./known-issues.md)); light hex text input name ([KI-02](./known-issues.md)). |

### Table 2: Success Criteria, Level AA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.2.4 Captions (Live)** | Not Applicable | No live synchronized media. |
| **1.2.5 Audio Description (Prerecorded)** | Not Applicable | No prerecorded synchronized media. |
| **1.3.4 Orientation** (2.1 and 2.2) | Supports | Layouts work in portrait and landscape. |
| **1.3.5 Identify Input Purpose** (2.1 and 2.2) | Supports | Auth and profile inputs use appropriate autocomplete where applicable. |
| **1.4.3 Contrast (Minimum)** | Supports | Theme tokens and axe `color-contrast` on smoke routes; custom brand colours warn when below AA (`brandPassesAa` on Appearance). High-contrast mode available. |
| **1.4.4 Resize Text** | Partially Supports | Browser zoom supported; no in-app text-size / dyslexia font preference yet ([KI-04](./known-issues.md)). |
| **1.4.5 Images of Text** | Supports | UI text is real text, not images of text. |
| **1.4.10 Reflow** (2.1 and 2.2) | Supports | Responsive layouts; WCAG 2.2 browser tests sample mobile widths. |
| **1.4.11 Non-text Contrast** (2.1 and 2.2) | Supports | Focus ring and input borders meet ≥3:1 in light/dark/high-contrast tokens on audited surfaces. |
| **1.4.12 Text Spacing** (2.1 and 2.2) | Supports | Content remains usable with increased text spacing. |
| **1.4.13 Content on Hover or Focus** (2.1 and 2.2) | Supports | Tooltips/hover cards are dismissible and do not obscure pointer-only content permanently. |
| **2.4.5 Multiple Ways** | Supports | Navigation via sidebar, command palette, and direct URLs. |
| **2.4.6 Headings and Labels** | Partially Supports | Page headings and field labels generally present; light hex naming gap [KI-02](./known-issues.md). |
| **2.4.7 Focus Visible** | Supports | Visible focus rings on controls (`ring` tokens); sidebar Save-bar focus checks in `Wcag22BrowserTest`. |
| **2.4.11 Focus Not Obscured (Minimum)** (2.2 only) | Supports | Sticky Save bar focus visibility covered by `Wcag22BrowserTest` (desktop and mobile). |
| **2.5.7 Dragging Movements** (2.2 only) | Supports | Sidebar module reorder exposes Move up / Move down (`appearance/sidebar.tsx`; #537). Chart time-range zoom has a non-drag custom range alternative (`TimeRangeBrowserTest`). |
| **2.5.8 Target Size (Minimum)** (2.2 only) | Supports | Shared `target-size` axe coverage in the Accessibility CI job / smoke suite; control scale defaults to 32px. |
| **3.1.2 Language of Parts** | Supports | UI strings come from locale files; no mixed-language chrome beyond user content. |
| **3.2.3 Consistent Navigation** | Supports | Sidebar/settings nav consistent across pages. |
| **3.2.4 Consistent Identification** | Supports | Components reuse consistent names and icons. |
| **3.3.3 Error Suggestion** | Supports | Validation messages identify the problem and correction when known. |
| **3.3.4 Error Prevention (Legal, Financial, Data)** | Supports | Destructive actions use confirmation dialogs; settings Save bars confirm writes. |
| **3.3.8 Accessible Authentication (Minimum)** (2.2 only) | Supports | Password paste allowed; password managers supported; passkeys/2FA available without cognitive function tests (`Wcag22BrowserTest`). |
| **4.1.3 Status Messages** (2.1 and 2.2) | Supports | Live regions for toasts and shared announcer (`live-announcer.ts`); settings save bar; assistant drawer `aria-live="polite"`; sidebar reorder status region. |

### Table 3: Success Criteria, Level AAA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| All WCAG 2.x Level AAA criteria | Not Evaluated | AAA is out of scope for this report. |

---

## Revised Section 508 Report

### Chapter 3: Functional Performance Criteria (FPC)

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 302.1 Without Vision | Partially Supports | Screen-reader-oriented structure exists (landmarks, skip link, live regions, chart data tables). Scroll-region and overlay focus gaps limit equivalence ([known-issues.md](./known-issues.md)). |
| 302.2 With Limited Vision | Partially Supports | Contrast modes and zoom; no in-app large-text preference ([KI-04](./known-issues.md)). |
| 302.3 Without Perception of Color | Supports | Status not colour-only. |
| 302.4 Without Hearing | Supports | No hearing-required content in admin UI. |
| 302.5 With Limited Hearing | Supports | No audio-dependent UI. |
| 302.6 Without Speech | Supports | Speech not required. |
| 302.7 With Limited Manipulation | Partially Supports | Keyboard supported for primary tasks; scrollable `PageLayout` region and some overlay focus returns remain ([KI-01](./known-issues.md), [KI-03](./known-issues.md)). |
| 302.8 With Limited Reach and Strength | Supports | Standard pointer/keyboard targets. |
| 302.9 With Limited Language, Cognitive, and Learning Abilities | Partially Supports | Clear labels and errors generally; complex fleet/report screens remain demanding. |

### Chapter 4: Hardware

Not Applicable — Excubia is software (web application); no hardware ICT is supplied.

### Chapter 5: Software

Excubia is a web application accessed through browsers. Criteria that apply only to platform software (502 Interoperability with Assistive Technology for non-web, 503 Applications) are **Not Applicable**; web content is reported via WCAG tables above and Chapter 5 WCAG mapping below.

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 501.1 Scope – Incorporation of WCAG 2.0 AA | Partially Supports | See WCAG 2.x tables (product targets WCAG 2.2 AA; residual gaps listed in [known-issues.md](./known-issues.md)). |
| 502 Interoperability with Assistive Technology | Not Applicable | Web content, not platform software. |
| 503 Applications | Not Applicable | Web content, not platform software. |
| 504 Authoring Tools | Not Applicable | Excubia is a monitoring dashboard, not an authoring tool for end-user published content. |

### Chapter 6: Support Documentation and Services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 602.2 Accessibility and Compatibility Features | Partially Supports | Accessibility behaviour is documented in-repo (`docs/accessibility.md`, this ACR). |
| 602.3 Electronic Support Documentation | Partially Supports | Docs are HTML/Markdown. Conformance of any external docs site is not fully re-audited in this report. |
| 602.4 Alternate Formats for Non-Electronic Support Documentation | Not Applicable | Support is electronic. |
| 603.2 Information on Accessibility and Compatibility Features | Partially Supports | This ACR and accessibility docs; no separate phone support script. |
| 603.3 Accommodation of Communication Needs | Supports | GitHub issues and security contact accept text; no voice-only channel required. |

---

## EN 301 549 Report

### Chapter 9: Web (cross-reference)

Chapter 9 maps to WCAG 2.1 Level AA (EN 301 549 V3.2.1). Excubia is evaluated to **WCAG 2.2 A/AA** (superset for web). Conformance for Clause 9 equals the WCAG tables above: **Partially Supports** overall where WCAG rows are Partially Supports; **Supports** / **Not Applicable** otherwise. Do not duplicate every WCAG row here.

| Clause | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 9.1–9.4 WCAG 2.1 Level A and AA success criteria | Partially Supports | See WCAG Tables 1–2. Open gaps [KI-01](./known-issues.md)–[KI-04](./known-issues.md). |

### Chapter 10: Non-web documents

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 10.x Non-web documents | Not Applicable | Product does not ship non-web electronic documents as the primary ICT. Exported files created by operators are outside this ACR. |

### Chapter 11: Software

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 11.1–11.5 Non-web software | Not Applicable | Excubia is delivered as web content (Clause 9), not closed non-web software. |

### Chapter 12: Documentation and support services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 12.1.1 Accessibility and compatibility features | Partially Supports | Documented in `docs/accessibility.md`, this ACR, and product notes. |
| 12.1.2 Accessible documentation | Partially Supports | Markdown/HTML documentation; full docs-site audit deferred. |
| 12.2.2 Information on accessibility and compatibility features | Partially Supports | Same as 12.1.1 / Section 508 603.2. |
| 12.2.3 Effective communication | Supports | Text-based GitHub / security channels. |
| 12.2.4 Accessible documentation (support) | Partially Supports | Same as 12.1.2. |

---

## Legal disclaimer

This Accessibility Conformance Report is based on evaluation of Excubia 0.1.0-beta.1 as of 4 December 2026. It is provided for procurement and operator information. Automated testing and code review cannot guarantee the absence of all barriers. Conformance claims apply only to the product version and scope described above. VPAT® is a registered service mark of ITI; this document follows the VPAT® 2.5 International edition structure in Markdown form.
