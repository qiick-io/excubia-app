### Changed

- **Live health.** The dashboard and the project overview reload live health 40 seconds after each background interval starts (`EXCUBIA_BACKGROUND_INTERVAL_MINUTES`, every 15 minutes by default), not every 5 minutes. An open page no longer wakes a database that sleeps when idle between the scheduled tasks. A hidden tab skips the reload.
