### Fixed

- Delete the expired OAuth tokens and codes of AI clients every day, 30 days after they expire. Until now they stayed until the client was deleted or the account was erased. If your own cron already runs `passport:purge`, remove it.
