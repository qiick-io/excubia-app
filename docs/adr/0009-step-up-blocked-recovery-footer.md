# 0009 Step-up blocked recovery footer

## Status

Accepted

## Date

2026-12-16

## Context

OAuth consent and admin connected-app revocation share a step-up dialog. When the account has no eligible method, a text link in the dialog body made the route to Security easy to miss.

## Decision

Adopt the shared App UI footer action in both dialogs. Show a warning and put **Set up passkey or 2FA** next to Cancel. Focus Cancel when the dialog opens.

## Alternatives considered

Styling the body link more prominently would still leave the required action outside the footer.

## Consequences

The footer opens the existing account Security route and the user restarts the action after enrollment. The route and sensitive actions retain their existing confirmation checks.

## Links

- [App UI footer decision](https://github.com/qiick-io/app-ui/pull/469)
- Implementation: [Excubia #751](https://github.com/qiick-io/excubia-app/pull/751)
