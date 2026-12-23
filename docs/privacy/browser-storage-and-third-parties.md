# Browser storage and third parties

What this product stores in the browser (cookies, `localStorage`, `sessionStorage`, IndexedDB) and every third-party origin the browser contacts, for the ePrivacy Directive and GDPR. "Strictly necessary" means the item is needed to serve the page or run a feature the person asked for; "user-requested preference" means it remembers a choice the person made and is not strictly necessary, so it needs consent where the ePrivacy Directive applies.

A PR that adds a cookie, a browser-storage key or an outbound browser request updates this page.

## Cookies

The `__Host-` prefix is applied to the session, CSRF and preference cookies on HTTPS (`UseHostBoundCookiesMiddleware`), so those cookies are `Secure`, host-bound and `Path=/`.

| Name                                 | Purpose                                                                                                 | Lifetime                                             | Category                  |
| ------------------------------------ | ------------------------------------------------------------------------------------------------------- | ---------------------------------------------------- | ------------------------- |
| `__Host-excubia-session`             | Session identification (host-bound, HTTPS-only)                                                         | `SESSION_LIFETIME` (120 minutes) + 24 hours absolute | Strictly necessary        |
| `__Host-XSRF-TOKEN`                  | CSRF token, read by JavaScript and sent as `X-XSRF-TOKEN`                                               | Session                                              | Strictly necessary        |
| `__Host-oidc_logout_state`           | Matches the return from the identity provider after an SSO logout (`oidc_logout_state` over plain HTTP) | 10 minutes, or until the return                      | Strictly necessary        |
| `__Host-appearance`                  | Theme choice (light/dark/system), applied before paint for SSR hydration                                | 365 days                                             | User-requested preference |
| `__Host-accessibility_high_contrast` | High-contrast mode, applied before paint for SSR hydration                                              | 365 days                                             | User-requested preference |
| `__Host-accessibility_reduce_motion` | Reduce-motion mode, applied before paint for SSR hydration                                              | 365 days                                             | User-requested preference |
| `__Host-table_density_compact`       | Compact table density, applied before paint for SSR hydration                                           | 365 days                                             | User-requested preference |
| `sidebar_state`                      | Sidebar expanded or collapsed (set by the shadcn `Sidebar`, not `__Host-` prefixed)                     | 7 days                                               | User-requested preference |

`__Host-XSRF-TOKEN` and the preference cookies are not `HttpOnly` (JavaScript reads them); `__Host-excubia-session` and `__Host-oidc_logout_state` are `HttpOnly`. All `__Host-` cookies are `Secure` and `SameSite=Lax`.

## Browser storage

### localStorage

| Key                                     | Purpose                                | Category                  |
| --------------------------------------- | -------------------------------------- | ------------------------- |
| `appearance`                            | Theme choice (light/dark/system)       | User-requested preference |
| `accessibility_high_contrast`           | High-contrast toggle                   | User-requested preference |
| `accessibility_reduce_motion`           | Reduce-motion toggle                   | User-requested preference |
| `table_density_compact`                 | Compact table density                  | User-requested preference |
| `shortcuts_single_key_off`              | Disable single-key shortcuts           | User-requested preference |
| `excubia.palette.recent.{publicUserId}` | Command palette recent pages, per user | User-requested preference |

### sessionStorage and IndexedDB

None.

## Third-party origins the browser contacts

None by default. The Content Security Policy is the `strict` nonce-based profile from `qiick/laravel-http-basics`: no external origin is allowed by default, and `connect-src` is open only for the self-hosted Reverb WebSocket. The browser contacts no third-party origin unless the operator configures one.

Server-side processors (the AI provider when the assistant is on, alert channels, the Have I Been Pwned password check, upload scanning and the remote security log collector) are described in [privacy.md](privacy.md); they are not browser requests.

## Self-hosted, no external dependency

- **Fonts:** `@fontsource-variable/geist` and `@fontsource-variable/geist-mono` are bundled in the build and served from the same origin.
- **Realtime:** Laravel Reverb is self-hosted; the `pusher-js` client is bundled, so the WebSocket connects to the operator's own server.
- **Vite dev server:** present only in local development, never in a production build.
- **npm dependencies:** bundled by Vite; the browser loads no runtime CDN script, style or font.
