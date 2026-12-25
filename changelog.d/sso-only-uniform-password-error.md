### Security

- **SSO-only mode no longer reveals that a password is right.** A correct password of a user who must use SSO got its own error message, so someone could test leaked passwords without signing in. It now fails like a wrong one.
