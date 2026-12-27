### Fixed

- **Report push.** A report whose schedule lists the same `taskId` twice (for example two unnamed `Schedule::call` closures with the same expression) is no longer rejected with HTTP 422. The repeated entries become one scheduled task, because their runs carry the same id. That task is expected wherever any of the entries runs, so a failed run is never hidden behind one entry's narrower environments or maintenance setting.
