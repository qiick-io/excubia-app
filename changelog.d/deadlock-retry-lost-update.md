### Fixed

- **Saving users and groups, deleting roles.** When the database stopped such a change with a deadlock and it was tried again, the page reported success but the name, email or status of the user, or the name of the group, was not saved, and the role was not deleted. A new group failed instead.
