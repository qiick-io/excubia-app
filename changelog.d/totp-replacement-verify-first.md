### Security

- **Authenticator app replacement.** Security → **Replace authenticator app** keeps the current app working until a code from the new one is confirmed, instead of overwriting it in place. After the confirmation Excubia signs out your other browsers, disconnects connected apps and records a separate `two_factor_replaced` activity event. The confirm code of any authenticator setup counts as used for sign-in and identity confirmation. See `UPGRADING.md`.
