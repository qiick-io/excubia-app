<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Preserves deletion-time access to project history for the lifetime of the deletion activity. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_project_activity_viewers', function (Blueprint $table): void {
            $table->foreignId('activity_id')->constrained('activity_log')->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->primary(['activity_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_project_activity_viewers');
    }
};
