### Changed

- **`EXCUBIA_BACKGROUND_INTERVAL_MINUTES`** is rounded down to a divisor of 60. A value such as `7` ran the tasks at uneven times around the hour.

### Fixed

- **Interface texts.** Three search boxes and seven other places showed a translation key such as `common.search` instead of a text.
- **Accessibility.** The checks and routes tables on the project pages have their own names for screen readers.
- **Findings** lose the invisible characters that make a text read in reverse order when a report arrives.

### Security

- **Email changed by an administrator.** The person's old address gets the same notice as after their own change.
