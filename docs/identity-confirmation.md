# Confirm your identity

Excubia asks you to confirm your identity when you open **Settings → Security** or **Sessions**, and for sensitive actions such as changing your email address, removing a passkey, revoking an API key, or deleting your account. Creating a project also asks for confirmation because Excubia issues its first push token at the same time. A recent confirmation can be reused where the action allows it for up to five minutes. Changes that require their own confirmation prompt again when you submit them.

Excubia offers your passkey first when this browser can use it, then an authenticator code and a password when the action accepts them. Choose **Use another method** to see the eligible alternatives. For passkey removal, an email change, or account deletion, an account with an enrolled passkey or confirmed authenticator needs a verified passkey, a password and authenticator code together, or a fresh linked-provider sign-in with verified MFA. A local password-only account can use its password to change its email address or delete its account. Account deletion also asks you to type your account name.

Setting up an authenticator app asks once: the same confirmation shows its QR code and setup key and accepts the first code, in the same browser, for five minutes. You cannot remove your last passkey when your account has no password and no linked provider sign-in. Add another passkey or set a password first.

When you choose to sign in again at your linked provider, keep the original browser tab open. Sign in with the same account and complete the provider's MFA prompt. Return to the original tab to finish. If your provider cannot supply the required evidence, choose an eligible local method or contact the operator for help.

To replace a lost passkey, open **Account recovery** and register the replacement device using a saved recovery code. Each code works once and the confirmation only applies to that replacement. If you sign in using a recovery code, Excubia first asks you to verify a new authenticator app or add a passkey. Save the new recovery codes it shows after enrollment. Sensitive actions still ask for a fresh confirmation.

After a password reset, Excubia offers to sign out your other browsers. That offer works separately from confirming a sensitive action in Settings.
