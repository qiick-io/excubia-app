<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Laravel\AccessSchema;

return new class extends Migration
{
    /**
     * The package supports optional instance principals. Excubia uses the
     * principal table as its membership relation, with a required tenant.
     */
    public function up(): void
    {
        $this->setOrganisationIsNullable(false);
        Schema::table('principals', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->unique(['organisation_id', 'user_id'], 'principal_organisation_member_unique');
        });
        Schema::table('user_groups', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
        });
        AccessSchema::ensureConstraints();
    }

    public function down(): void
    {
        Schema::table('user_groups', function (Blueprint $table): void {
            $table->dropForeign(['organisation_id']);
        });
        Schema::table('principals', function (Blueprint $table): void {
            $table->dropForeign(['organisation_id']);
            $table->dropUnique('principal_organisation_member_unique');
        });
        $this->setOrganisationIsNullable(true);
        AccessSchema::ensureConstraints();
    }

    private function setOrganisationIsNullable(bool $isNullable): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            // PostgreSQL forbids rewriting the type behind a generated column.
            DB::statement($isNullable
                ? 'ALTER TABLE principals ALTER COLUMN organisation_id DROP NOT NULL'
                : 'ALTER TABLE principals ALTER COLUMN organisation_id SET NOT NULL');

            return;
        }

        Schema::table('principals', fn (Blueprint $table) => $table->uuid('organisation_id')->nullable($isNullable)->change());
    }
};
