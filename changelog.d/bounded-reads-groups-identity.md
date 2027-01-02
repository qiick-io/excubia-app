### Fixed

- **Large user and group inventories.** The Groups list previews at most 100 members and project groups per group; when a group has more, its drawer leaves that list as it is on save, and members change from each user's drawer. The drawer searches project groups page by page. Group saves compute member and project-scope changes in SQL and remove members in pages, and a user's group memberships are updated in pages. Form validation looks up only the submitted projects and groups. Identity confirmation hashes a group's members and projects in locked pages. The last-super-admin and break-glass checks read only super-admin role holders, and guarded writes lock users in ID pages without loading every active account.

### Changed

- **Group updates without `users` or `project_groups`.** A group update that leaves out `users` now keeps the members, as one without `project_groups` already kept the project scope.
