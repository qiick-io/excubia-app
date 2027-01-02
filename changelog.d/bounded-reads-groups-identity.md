### Fixed

- **Large user and group inventories.** Group saves compute member and project-scope changes in SQL and remove members in pages. Form validation looks up only the submitted projects and groups. Identity confirmation hashes a group's members and projects in locked pages. The last-super-admin and break-glass checks read only super-admin role holders, and guarded writes lock users in ID pages without loading every active account.
