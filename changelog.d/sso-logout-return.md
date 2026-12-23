### Fixed

- **SSO logout address.** The post-logout address that `php artisan oidc:configure` prints is now `{APP_URL}/auth/oidc/logged-out`. That page checks that the logout started in the same browser, then opens the login page.

### Upgrade notes

- Register `{APP_URL}/auth/oidc/logged-out` as a post-logout redirect URI at the identity provider if you registered `{APP_URL}/login`.
