# Upgrading Excubia

## Shared identity confirmation

Deploy Laravel Access RC.4 or later with the application's normal additive migrations before serving requests to the new version. The migrations create separate tables for confirmation state and recovery-code generation. Existing accounts, authenticators, and browser sessions keep their data. Confirm that all application nodes use the same application key, writer database, server-side session store, and rate limiter.

Security and Sessions prompt again the first time they are opened after this upgrade. Confirmation expires after five minutes. Sensitive writes use a fresh, single-use confirmation tied to the action and what was submitted. Open drafts stay in the originating browser tab while you confirm. The named Fortify password and passkey confirmation routes still support their original browser responses.

Linked SSO uses the existing registered OIDC callback. SSO-only accounts without an eligible local factor lose access to **Settings → Security** and **Sessions** if the provider sends neither `mfa` nor `hwk` in the signed `amr` and sends no agreed MFA `acr`. Configure each provider before upgrading. Set `ACCESS_STEP_UP_OIDC_MFA_ACR` to a JSON object such as `{"https://identity.example.org":["urn:example:mfa"]}` for exact issuer-specific values. Test fresh, same-account confirmation at each issuer with an SSO-only account. The Account recovery page remains available with instructions to contact the operator.

A user with only a local password can use it for an email change, password change, or account deletion. Users with passkeys or an authenticator may need stronger evidence. Account deletion also requires typing the account name. A saved recovery code can confirm enrollment of a replacement passkey, including on an SSO-linked account with an authenticator app. See [Identity confirmation](docs/identity-confirmation.md) for user-facing instructions.

After signing in with a saved recovery code, users go to Account recovery to verify a new authenticator app or add a passkey before confirming sensitive changes. Successful enrollment replaces the saved recovery codes and sends a security notification.

To roll back the application, deploy the previous code and dependencies together. Leave the additive tables and columns in place. The older code does not use confirmation records created by the newer version.
