### Added

- **Alert mutes over MCP and in the assistant.** The new `list-alert-mutes` tool lists the active mutes and the open or coming maintenance windows of a project, whoever set them up. `unmute-alert` can now also end a single mute by its id. Both need `can-manage-alerts`, and the activity log records each ended mute or window ([MCP tools](docs/mcp.md#tools)).
