### Changed

- **Live health.** The dashboard and the project overview reload live health only between 40 and 80 seconds after each background interval starts (`EXCUBIA_BACKGROUND_INTERVAL_MINUTES`, every 15 minutes by default), counted in server time, instead of every 5 minutes. An open page no longer wakes a database that sleeps when idle between the scheduled tasks. A hidden tab skips the reload. A tab that comes back with data older than an interval reloads at once. Both cards show the time of their data ("updated at").
