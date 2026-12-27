<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Qiick\Audit\Audit;

/**
 * The next migration writes audit entries, and qiick/laravel-audit 1.0.0-rc.14 writes them with
 * `retention_digest`. A database that has not run it yet gets that column and
 * `audit_chain_evidence` first, from the package's own migration. With no sealed rows yet, the
 * package's later run of the same migration still passes. A database that already ran it may
 * hold sealed rows, which the package initialises only once, so it waits for the package run.
 */
return new class extends Migration
{
    private const string AUDITED_MIGRATION = '2026_12_02_100000_provision_organisation_access';

    private const string PACKAGE_MIGRATION = '/database/migrations/2026_12_27_000000_create_audit_chain_evidence_table.php';

    public function getConnection(): ?string
    {
        return $this->packageMigration()->getConnection();
    }

    public function up(): void
    {
        if (in_array(self::AUDITED_MIGRATION, app('migrator')->getRepository()->getRan(), true)) {
            return;
        }

        $packageMigration = $this->packageMigration();

        // Laravel's migrator finds up() the same way: the Migration base class does not declare it.
        if (! method_exists($packageMigration, 'up')) {
            throw new LogicException('The qiick/laravel-audit chain evidence migration has no up() method.');
        }

        $packageMigration->up();
    }

    /** The package migration owns the teardown. */
    public function down(): void {}

    private function packageMigration(): Migration
    {
        return require dirname((string) (new ReflectionClass(Audit::class))->getFileName(), 2).self::PACKAGE_MIGRATION;
    }
};
