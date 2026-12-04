<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Laravel\AccessSchema;

/**
 * Allow the nullable column required by Access while its organisation rule
 * continues to require a tenant for every Excubia principal.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setOrganisationIsNullable(true);
    }

    public function down(): void
    {
        $this->setOrganisationIsNullable(false);
    }

    private function setOrganisationIsNullable(bool $isNullable): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            // The generated access keys depend on this column, so only change its nullability.
            $connection->statement($isNullable
                ? 'ALTER TABLE principals ALTER COLUMN organisation_id DROP NOT NULL'
                : 'ALTER TABLE principals ALTER COLUMN organisation_id SET NOT NULL');
        } else {
            Schema::table('principals', function (Blueprint $table) use ($isNullable): void {
                $table->uuid('organisation_id')->nullable($isNullable)->change();
            });
        }

        // SQLite rebuilds the table when a column changes and drops its triggers.
        AccessSchema::ensureConstraints();
    }
};
