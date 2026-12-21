<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding lifecycle across reports (#18). One `findings` row per project and core `fingerprint`
 * (sha256 of check id, subject and advisory id): when it was first and last seen, whether a later
 * report resolved it, how often it came back, and an optional dismissal with its classification
 * and baseline for detecting a regression. `finding` keeps the row of the last report that
 * had it, so a resolved finding still reads well. `finding_events` is the per-finding history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('findings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->string('check_id', 100);
            $table->string('severity', 16);
            // open or resolved (FindingStatusEnum).
            $table->string('status', 16);
            $table->json('finding');
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedInteger('reopened_count')->default(0);
            $table->dateTime('dismissed_at')->nullable();
            // Inclusive, as the `until` of an excubia.json ignore rule.
            $table->date('dismissed_until')->nullable();
            $table->string('dismissed_kind', 16)->nullable();
            $table->string('dismissed_reason', 500)->nullable();
            $table->string('dismissed_severity', 16)->nullable();
            $table->char('dismissed_details_hash', 64)->nullable();
            $table->foreignId('dismissed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Who is on it (#254): optional assignee; a deleted user leaves the finding unassigned.
            $table->foreignId('assigned_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->datetimes();

            $table->unique(['project_id', 'fingerprint']);
            $table->index(['project_id', 'status', 'severity']);
            $table->index('dismissed_by_user_id');
        });

        Schema::create('finding_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finding_id')->constrained()->cascadeOnDelete();
            // The lifecycle transition (FindingEventEnum).
            $table->string('event', 16);
            // The report that opened, resolved or reopened it; null for dismissals and pruned reports.
            $table->foreignId('health_report_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('dismissal_kind', 16)->nullable();
            $table->string('reason', 500)->nullable();
            $table->date('until')->nullable();
            $table->dateTime('occurred_at');
            // Who is on it (#254): assignee recorded on an assignment event.
            $table->foreignId('assigned_user_id')->nullable()->index()->constrained('users')->nullOnDelete();

            $table->index(['finding_id', 'occurred_at']);
            $table->index(['event', 'occurred_at']);
            // The report prune nulls these out; user deletion too.
            $table->index('health_report_id');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finding_events');
        Schema::dropIfExists('findings');
    }
};
