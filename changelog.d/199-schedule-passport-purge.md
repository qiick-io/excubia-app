### Fixed

- Delete the expired OAuth tokens and codes of AI clients every day, more than 30 days after they expire (`excubia:prune-oauth-tokens`). Until now they stayed until the client was deleted or the account was erased. The task works in batches of 500 rows. If your own cron runs `passport:purge`, remove it.
