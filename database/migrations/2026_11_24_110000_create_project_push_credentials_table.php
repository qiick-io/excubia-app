<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_push_credentials', static function (Blueprint $table): void {
            $table->foreignId('project_id')->primary()->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->restrictOnDelete();
            $table->foreignUuid('actor_principal_id')->unique()->constrained('principals')->restrictOnDelete();
            $table->foreignUuid('ceiling_principal_id')->unique()->constrained('principals')->restrictOnDelete();
            $table->unsignedInteger('ceiling_version')->default(1);
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_push_credentials');
    }
};
