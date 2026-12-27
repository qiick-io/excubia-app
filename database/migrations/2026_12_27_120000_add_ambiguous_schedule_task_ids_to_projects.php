<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many task ids of the project's last applied schedule are ambiguous: entries that share a
 * `taskId` but differ, left out of the inventory (StoreScheduleInventoryAction). Additive, with
 * a 0 default, so it applies to a database with data (docs/convention-exceptions.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits the column on its own, so a repeated run finds it.
        if (! Schema::hasColumn('projects', 'ambiguous_schedule_task_ids')) {
            Schema::table('projects', static fn (Blueprint $table) => $table->unsignedSmallInteger('ambiguous_schedule_task_ids')->default(0));
        }
    }

    public function down(): void
    {
        Schema::table('projects', static fn (Blueprint $table) => $table->dropColumn('ambiguous_schedule_task_ids'));
    }
};
