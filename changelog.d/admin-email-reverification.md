### Security

- **Changed email addresses.** When an admin changes a user's email, the new address is no longer treated as verified, so SSO does not link an account by an unproven address. Every email change, the user's own included, now sends the verification mail to the new address.

### Upgrade notes

- After an email change the user must open the verification link before using the dashboard again. Check that outgoing mail works (`MAIL_*`) before you change addresses: with `MAIL_MAILER=log` the link is only in the application log.
