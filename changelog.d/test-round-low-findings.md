### Fixed

- **Account erasure** also deletes the person's pinned projects.
- **User names** lose the invisible characters that make a name read in reverse order.
- **Project update.** A request without `is_enabled` keeps the project's state instead of disabling it.
- **Exceptions.** A first occurrence reported after the last one is stored with the time of the last one.

### Security

- **AI fix prompts.** The check name and the evidence link of a finding now sit inside the block marked as untrusted project data.
