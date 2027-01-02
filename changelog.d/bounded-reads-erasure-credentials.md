### Fixed

- **Erasure and credential backlogs.** `excubia:resume-erasures` and the API key eraser read open requests in ID pages. The alert scrub reads the person's alerts and their notifications in ID pages, and scrubs each alert's notifications before the alert lets go of the person's ID, so a resumed erasure still finds them. API key expiry notices, account-recovery revocation and retired-key revocation process keys in ID pages.
