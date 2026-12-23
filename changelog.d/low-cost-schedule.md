### Added

- **Queue without a permanent worker.** `EXCUBIA_QUEUE_RUNNER=scheduler` lets the scheduler work the queue in short runs, and starts one after a web request that queued a job. The default, `worker`, is unchanged.
- **Intervals.** `EXCUBIA_BACKGROUND_INTERVAL_MINUTES` sets how often the frequent scheduled tasks run, `EXCUBIA_PUSH_INTERVAL_MINUTES` the longest interval at which projects push runtime. Both default to 15.

### Changed

- **Background work.** The tasks that ran every minute now run every 15 minutes, and between them nothing queries the database, so one that suspends when idle can sleep. A minute without a due task, `/up`, `/health/live` and unknown URLs no longer read the database.
- **Alerts.** A failed scheduled task alerts when its runtime push arrives. A server counts as silent after 19 minutes instead of 5, and a failing check alerts at its first failing sample when pushes are more than 5 minutes apart.
- **Live health** on the dashboard and the project overview reloads every 5 minutes instead of every minute.

### Upgrade notes

- For alerts within minutes, as before, set `EXCUBIA_BACKGROUND_INTERVAL_MINUTES=1` and `EXCUBIA_PUSH_INTERVAL_MINUTES=1`.
- After the upgrade choose **Refresh now** on the system project, so its schedule shows the new frequencies. Otherwise it can alert `schedule.scheduler_down` once, until the daily report.
- To let a database on Laravel Cloud sleep, follow [the deploy runbook](docs/runbooks/deploy.md#laravel-cloud-at-low-cost).
