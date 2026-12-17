# Upgrading Excubia

## Shared identity confirmation

Deploy Laravel Access RC.3 or later with the application's normal additive migrations before serving requests to the new version. The migration adds the package's confirmation state table and an optional recovery-code generation marker to the users table. Existing accounts, authenticators, and browser sessions keep their data. Confirm that all application nodes use the same application key, writer database, server-side session store, and rate limiter.

Security and Sessions prompt again the first time they are opened after this upgrade. Confirmation expires after five minutes. Sensitive writes use a fresh, single-use confirmation tied to the action and what was submitted. Open drafts stay in the originating browser tab while you confirm. The named Fortify password and passkey confirmation routes still support their original browser responses.

Linked SSO uses the existing registered OIDC callback. Configure the provider to return a signed `amr` with `mfa` or `hwk`, or configure an exact issuer-specific MFA `acr` agreed with that provider. Set `ACCESS_STEP_UP_OIDC_MFA_ACR` to a JSON object such as `{"https://identity.example.org":["urn:example:mfa"]}`. Check the prompt and same-account return at each configured issuer before upgrading production. A provider password by itself cannot confirm sensitive actions.

A user with only a local password can use it for an email change, password change, or account deletion. Users with passkeys or an authenticator may need stronger evidence. Account deletion also requires typing the account name. Keep a saved recovery code if you rely on a passkey. See [Identity confirmation](docs/identity-confirmation.md) for user-facing instructions.

To roll back the application, deploy the previous code and dependencies together. Leave the additive tables and columns in place. The older code does not use confirmation records created by the newer version.
