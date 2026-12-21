<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports pushed by excubia-core. The summary columns let the overview list projects without
 * decoding every report; `batch_id` makes a repeated push idempotent. `release` and
 * `deployed_at` come from the report (#106): a report with `deployed_at` is a deploy marker.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch_id');
            $table->dateTime('received_at');
            $table->dateTime('generated_at');
            $table->string('release', 100)->nullable();
            $table->dateTime('deployed_at')->nullable();
            $table->string('worst_severity', 16)->nullable();
            $table->unsignedInteger('critical_count')->default(0);
            $table->unsignedInteger('high_count')->default(0);
            $table->unsignedInteger('medium_count')->default(0);
            $table->unsignedInteger('low_count')->default(0);
            $table->unsignedInteger('info_count')->default(0);
            // Check summary (#293): worst status among checks that ran, and their counts.
            $table->string('worst_check_status', 8)->nullable();
            $table->unsignedInteger('checks_count')->default(0);
            $table->unsignedInteger('failed_checks_count')->default(0);
            $table->json('report');
            $table->datetimes();

            $table->unique(['project_id', 'batch_id']);
            $table->index(['project_id', 'received_at']);
            $table->index(['project_id', 'deployed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_reports');
    }
};
