### Added

- **SSO logout.** Logging out of an SSO session now also ends the session at the identity provider (OpenID Connect RP-Initiated Logout 1.0). If the provider has no logout address or cannot be reached, only the Excubia session ends, as before. Password and passkey logouts do not change.

### Upgrade notes

- Register `{APP_URL}/auth/oidc/logged-out` as a post-logout redirect URI at the identity provider before you upgrade. Without it, most providers show an error after logout. `php artisan oidc:configure` prints the address.
