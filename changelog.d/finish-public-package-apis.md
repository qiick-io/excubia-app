### Changed

- First-admin provisioning uses the instance group. When setup is already complete, the local seeder warns and skips and `excubia:create-user --role=super-admin` returns an error.
- Interactive user creation omits the reserved super-admin role. The CLI points to the [operator recovery guide](docs/self-hosting.md#recover-super-admin-access) when initial provisioning is refused.
