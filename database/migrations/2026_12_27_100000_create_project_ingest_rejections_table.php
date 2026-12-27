<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rejected pushes of a project whose token was accepted (a 413 or a 422), per endpoint, status,
 * reason and hour, for the project page and the System page. A table of its own, so the
 * project-less counters of `ingest_rejections` (401, 429) keep their upsert key without a null.
 * Never the body, the token or a value: the reason is a fixed word or a field name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_ingest_rejections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            // reports, runtime or exceptions.
            $table->string('endpoint', 16);
            $table->unsignedSmallInteger('status');
            // As in ingest_rejections: a fixed word or the first invalid field, list indexes as `*`.
            $table->string('reason', 100);
            // The start of the hour (UTC).
            $table->dateTime('bucket');
            $table->unsignedBigInteger('count');
            $table->unique(['project_id', 'endpoint', 'status', 'reason', 'bucket'], 'project_ingest_rejections_identity');
            $table->index('bucket');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_ingest_rejections');
    }
};
