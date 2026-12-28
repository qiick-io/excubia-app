### Fixed

- **Upgrade.** `excubia:upgrade` finishes with a review step only when `audit:verify` exits 1. Any other non-zero exit fails the upgrade, even if its output lists reviews. When a signal stops a child step, such as the fresh-process rerun, the upgrade prints the command to run it again, with the same environment and options.
