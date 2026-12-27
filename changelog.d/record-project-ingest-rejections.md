### Added

- **Ingest rejections per project.** A push whose token was accepted but that the app rejected (413 too large, 422 invalid) is now counted for its project, with the endpoint, status and the invalid field name, never a value. The project overview shows its rejections of the last 24 hours and the System page lists the projects affected.

### Changed

- **`push.rejected` alert.** A too large or invalid push of a project now raises `push.rejected` on that project at once, then at most once a day per endpoint while the pushes keep being rejected. Before, only token rejections (401, 403) alerted, so a daily report refused with 422 went unnoticed.
