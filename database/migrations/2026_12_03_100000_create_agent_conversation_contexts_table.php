<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;

return new class extends AiMigration
{
    public function up(): void
    {
        Schema::create('agent_conversation_contexts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('conversation_id', 36)->unique();
            $table->foreign('conversation_id')->references('id')
                ->on(config()->string('ai.conversations.tables.conversations', 'agent_conversations'))->cascadeOnDelete();
            $table->foreignUuid('organisation_id')->index()->constrained()->restrictOnDelete();
            $table->json('metadata');
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_conversation_contexts');
    }
};
