<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Laravel\AccessSchema;

return new class extends Migration
{
    /**
     * Add Excubia's tenant references to the Access tables. Access creates
     * the nullable principal column and enforces a tenant through its organisation rule.
     */
    public function up(): void
    {
        Schema::table('principals', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->unique(['organisation_id', 'user_id'], 'principal_organisation_member_unique');
        });
        Schema::table('user_groups', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
        });
        // SQLite rebuilds the tables when adding foreign keys, dropping their triggers.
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
        AccessSchema::ensureConstraints();
    }
};
