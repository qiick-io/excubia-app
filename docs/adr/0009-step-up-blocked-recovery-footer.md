# 0009 Step-up blocked recovery footer

## Status

Accepted

## Date

2026-12-16

## Context

OAuth consent and admin connected-app revocation share a step-up dialog. When the account has no eligible method, a text link in the dialog body made the route to Security easy to miss.

## Decision

Adopt the shared App UI footer action in both dialogs. Show a warning and put **Set up passkey or 2FA** next to Cancel. Focus Cancel when the dialog opens. When Security requires confirmation and password reset is enabled, offer the existing email reset flow through an explicit sign-out action. Reset redemption and the password change commit in one transaction. Each issued token can complete one reset, and a failed password change leaves the token usable until it expires.

## Alternatives considered

Styling the body link more prominently would still leave the required action outside the footer.

## Consequences

The footer opens the existing account Security route and the user restarts the action after enrollment. The Security route and sensitive actions retain their existing confirmation checks. People sign in again using their usual method after a reset, including SSO when required.

## Links

- [App UI footer decision](https://github.com/qiick-io/app-ui/pull/469)
- Implementation: [Excubia #751](https://github.com/qiick-io/excubia-app/pull/751)
