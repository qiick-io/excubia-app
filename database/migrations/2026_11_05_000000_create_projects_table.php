<?php

declare(strict_types=1);

use App\Models\Organisation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Projects that push their reports to the app. Only the SHA-256 hash of the push token is
 * stored; a null hash means the token was revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignUuid('organisation_id')->default(Organisation::DEFAULT_ID)->index()
                ->constrained('organisations')->restrictOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->unique(['organisation_id', 'name']);
            $table->unique(['organisation_id', 'slug']);
            $table->boolean('is_enabled')->default(true);
            // Excubia itself (#70): seeded, reported locally, never deleted.
            $table->boolean('is_system')->default(false);
            $table->string('visibility', 16)->default('everyone');
            $table->index(['organisation_id', 'visibility', 'id']);
            $table->string('push_token_hash', 64)->nullable()->unique();
            $table->timestamp('last_report_at')->nullable();
            // Laravel app.env last reported by a report or runtime batch (core #203); null when never sent.
            $table->string('environment', 64)->nullable();
            // When the project.stale alert was sent; cleared by the next report (#22).
            $table->timestamp('stale_alerted_at')->nullable();
            // Runtime entries of unknown types skipped on ingest (#111).
            $table->unsignedBigInteger('skipped_runtime_aggregates')->default(0);
            // Estimated AI spend per calendar month (USD) that alerts at 80 % and 100 % (#129); null is off.
            $table->decimal('ai_monthly_budget', 12, 2)->nullable();
            // Optional uploaded logo (#287): path on the files disk; null means initials avatar.
            $table->string('logo_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
