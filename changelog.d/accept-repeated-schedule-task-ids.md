### Fixed

- **Report push.** A report whose schedule lists the same `taskId` more than once (for example unnamed `Schedule::call` closures with the same expression) is no longer rejected with HTTP 422: its checks, upgrade plan and other scheduled tasks are stored as usual. Identical repeats are one scheduled task. Repeats that differ (timezone, environments, maintenance or grace) are not judged as late or failed, and the project page and the System page warn that those tasks need explicit names.
