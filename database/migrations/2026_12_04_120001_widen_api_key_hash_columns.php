<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Give current and recently rotated credentials the hash width required by
 * API Keys while preserving the existing digests and case-exact comparison.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            // SQLite already stores these as unbounded varchar.
            return;
        }

        $caseExactCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        Schema::table('api_keys', function (Blueprint $table) use ($caseExactCollation): void {
            $keyHash = $table->string('key_hash', 255)->change();
            $previousKeyHash = $table->string('previous_key_hash', 255)->nullable()->change();

            if ($caseExactCollation !== null) {
                $keyHash->collation($caseExactCollation);
                $previousKeyHash->collation($caseExactCollation);
            }
        });
    }

    public function down(): void
    {
        // Keep the wider columns because a newer release may have stored longer hashes.
    }
};
