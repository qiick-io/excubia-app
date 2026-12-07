<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Personal API keys (#315, #351) on the reference schema of qiick/laravel-api-keys 0.3
 * (`docs/reference-schema.md`).
 *
 * A key acts as its owner and never more. Only the SHA-256 of the full token is stored;
 * `key_prefix` holds the public part (`exc_{env}_{id}`), unique so a prefix names one row.
 * `owner_id` stays as the product's owner column until qiick/laravel-access lands
 * (docs/adoption-plan.md). Edited in place: no stable release yet (decision 2026-11-20).
 * Dated after qiick/laravel-access' `create_principals_table` (2026_11_24), which it references.
 *
 * Frozen with the package's pre-RC schema: `public_id` (F8), `revocation_reason`, every date column
 * `dateTime` (MySQL `TIMESTAMP` ends in 2038 and converts through the session time zone), and a
 * NO PAD binary collation on the case-exact columns (`utf8mb4_bin` pads trailing spaces).
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        $caseExactCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        // SQLite and PostgreSQL already compare text byte for byte.
        $caseExact = static fn (ColumnDefinition $column): ColumnDefinition => $caseExactCollation === null
            ? $column
            : $column->collation($caseExactCollation);

        Schema::create('api_keys', function (Blueprint $table) use ($caseExact): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $caseExact($table->string('key_prefix', 32))->unique();
            $caseExact($table->string('key_hash', 255))->unique();
            $table->unsignedSmallInteger('token_version')->default(1);
            $table->string('hash_algorithm', 16)->default('sha256');
            $caseExact($table->string('previous_key_prefix', 32))->nullable()->index();
            $caseExact($table->string('previous_key_hash', 255))->nullable();
            $table->dateTime('previous_key_valid_until')->nullable();
            $table->string('credential_kind', 16)->default('api_key');
            $table->uuid('oauth_client_id')->nullable()->index();
            // Soft-deleted users keep their keys; a hard delete must be refused, not erase evidence.
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // The owning principal outlives its user; removing it must never erase the key or its audit trail.
            $table->foreignUuid('owner_principal_id')->constrained('principals')->restrictOnDelete();
            $table->foreignUuid('organisation_id')->nullable()->index()->constrained('organisations')->restrictOnDelete();
            $table->foreignUuid('ceiling_principal_id')->nullable()->index()->constrained('principals')->restrictOnDelete();
            $table->foreignUuid('actor_principal_id')->nullable()->index()->constrained('principals')->restrictOnDelete();
            $table->unsignedInteger('ceiling_version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Beta keys use explicit resource scopes. Existing beta installations reissue keys after the reset.
            $table->json('scopes');
            $table->json('ip_allowlist')->nullable();
            $table->json('restrictions')->nullable();
            $table->unsignedInteger('rate_limit_per_minute')->nullable();
            $table->unsignedInteger('rate_limit_per_day')->nullable();
            $table->unsignedInteger('rate_limit_per_month')->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->dateTime('expiry_notice_claimed_at')->nullable();
            // Binds a claim to its worker and its selected expiry (qiick/laravel-api-keys 0.3.0-beta.3).
            $caseExact($table->string('expiry_notice_claim_token', 64))->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->string('last_used_user_agent', 512)->nullable();
            $table->dateTime('last_rotated_at')->nullable();
            $table->dateTime('exposed_at')->nullable()->index();
            $table->string('exposure_source', 64)->nullable();
            $table->dateTime('revoked_at')->nullable()->index();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 32)->nullable();
            $table->text('revocation_note')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->index(['credential_kind', 'revoked_at']);
            $table->index('owner_id');
            $table->index('owner_principal_id');
            $table->index('created_by');
            $table->index('revoked_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};
