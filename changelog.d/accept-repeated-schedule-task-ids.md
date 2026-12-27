### Fixed

- **Report push.** A report whose schedule lists the same `taskId` twice (for example two unnamed `Schedule::call` closures with the same expression) is no longer rejected with HTTP 422. The repeated entries merge into one scheduled task, because their runs carry the same id.
