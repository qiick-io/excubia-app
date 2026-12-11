<?php

declare(strict_types=1);

use App\Models\Organisation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generic project groups (#252): a client, a team, a product line or an environment. A project
 * may belong to several groups. Project access by group (#253) builds on these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A fresh MySQL migration drops tables and can leave this view behind.
        DB::statement('DROP VIEW IF EXISTS excubia_project_group_scopes');

        Schema::create('project_groups', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignUuid('organisation_id')->default(Organisation::DEFAULT_ID)->index()
                ->constrained('organisations')->restrictOnDelete();
            $table->string('name');
            $table->unique(['organisation_id', 'name']);
            $table->string('description', 1000)->nullable();
            $table->datetimes();
        });

        Schema::create('project_group_project', function (Blueprint $table): void {
            $table->foreignId('project_group_id')->constrained('project_groups')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->datetimes();

            // A primary key, not a unique index: managed MySQL (Laravel Cloud) sets sql_require_primary_key.
            $table->primary(['project_group_id', 'project_id']);
            $table->index('project_id');
        });

        // The left join gives an empty group's scope an identity before its first project joins.
        // A project on the other side of a boundary cannot witness group membership.
        DB::statement('CREATE VIEW excubia_project_group_scopes AS
            SELECT projects.id AS project_id, project_groups.public_id AS project_group_public_id,
                project_groups.organisation_id
            FROM project_groups
            LEFT JOIN project_group_project ON project_group_project.project_group_id = project_groups.id
            LEFT JOIN projects ON projects.id = project_group_project.project_id
                AND projects.organisation_id = project_groups.organisation_id');
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS excubia_project_group_scopes');
        Schema::dropIfExists('project_group_project');
        Schema::dropIfExists('project_groups');
    }
};
