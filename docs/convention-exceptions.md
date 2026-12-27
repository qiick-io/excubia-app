# Convention exceptions

Excubia App follows the fleet conventions (`docs/agents/conventions.md`, `docs/agents/code.md`). An exception that a check reads lives in `qiick-standards.json` (`conventions.divergences`, `divergences`) with its `reason`, `decision` and `review_by`. This page explains the exceptions that change how people work on the repository.

## Additive migrations before 1.0

**Rule.** Products freeze their migrations at the first stable tag. Before that, a schema change edits the table's `create_` migration, `add_` / `alter_` / `drop_` migrations are folded into the `create_` set, and databases are recreated (`docs/agents/code.md`, conformance C34, [ADR 0005](adr/0005-schema-freeze-at-first-stable.md)).

**Exception.** Excubia App no longer edits migrations in place, although it has no stable release yet:

- Migrations already on `develop` are never edited, renamed or deleted. A schema or stored-data change is a new migration that applies with `php artisan migrate --force` to a database with data, on SQLite, MySQL and PostgreSQL, with a safe backfill.
- These four migrations stay additive and are not folded into the `create_` set:
    - `2026_11_24_105000_constrain_principal_organisations.php`
    - `2026_12_02_100000_provision_organisation_access.php`
    - `2026_12_14_190000_align_package_schemas_for_rc1.php`
    - `2026_12_23_080000_add_identifier_dates_to_users.php`
- The production database is never reset. Local and test databases stay disposable (`migrate:fresh --seed` on the worktree's own database).

**Reason.** The production installation holds real data. Folding the migrations would need a production reset, which would lose that data.

**Recorded in.** `qiick-standards.json` → `divergences.C34` (`FoldedCreateMigrationsTest` lists the one migration whose name C34 matches). Decision: `knowledge/decisions/2026-12-27-excubia-additive-migrations` (the maintainer, 2026-12-27). Instituta has the same exception for the same reason.

**Ends.** At the first stable tag the fleet freeze covers the same ground, and `migrations-frozen` enforces it. Until then no CI check blocks an in-place edit: review catches it.
