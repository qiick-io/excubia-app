### Fixed

- **Upgrade.** `excubia:upgrade` finishes with a review step only when `audit:verify` exits 1. Any other non-zero exit fails the upgrade, even if its output lists reviews. When a signal stops the fresh-process rerun, the upgrade says to keep maintenance mode on and run it again.
