<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expand the live develop schemas to the qiick package 1.0.0-rc.1 contracts
 * without dropping rows. Package create_ migrations already ran under beta
 * names, so migrate skips their folded RC copies.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->runSafely($this->align(...));
    }

    /** Restore the previous writer's widths without dropping the added columns. */
    public function down(): void
    {
        $this->runSafely(function (): void {
            Schema::table('settings', function (Blueprint $table): void {
                $table->string('scope_id', 36)->default('')->change();
                $table->string('encryption', 64)->nullable()->change();
            });

            Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
                $table->string('scheme', 8)->default('v1')->change();
                $table->string('key_ref', 191)->nullable()->change();
            });

            Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
                $table->string('signature_schemes', 32)->change();
            });
        });
    }

    /** @param Closure(): void $update */
    private function runSafely(Closure $update): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() !== 'sqlite') {
            $update();

            return;
        }

        $wasLegacyAlterEnabled = (bool) $connection->scalar('PRAGMA legacy_alter_table');
        $connection->statement('PRAGMA legacy_alter_table = ON');

        try {
            Schema::withoutForeignKeyConstraints(fn () => $connection->transaction($update));
        } finally {
            $connection->statement('PRAGMA legacy_alter_table = '.($wasLegacyAlterEnabled ? 'ON' : 'OFF'));
        }
    }

    private function align(): void
    {
        $this->expandActivityLog();
        $this->clearIncompleteLegacySeals();
        $this->expandSettings();
        $this->expandOutbound();
        $this->expandOidc();
    }

    private function expandActivityLog(): void
    {
        if (! Schema::hasTable('activity_log')) {
            return;
        }

        $connection = Schema::getConnection();
        $binaryCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        $binary = static function (ColumnDefinition $column) use ($binaryCollation): ColumnDefinition {
            if ($binaryCollation !== null) {
                $column->collation($binaryCollation);
            }

            return $column;
        };

        $existingColumns = Schema::getColumnListing('activity_log');
        $pendingColumns = array_values(array_diff([
            'subject_morph_uuid',
            'causer_morph_uuid',
            'api_key_id',
            'api_key_created_by',
            'is_erasure_record',
            'chain_position',
            'previous_created_at',
            'chain_partition',
        ], $existingColumns));

        if ($pendingColumns !== []) {
            Schema::table('activity_log', function (Blueprint $table) use ($binary, $existingColumns): void {
                $binary($table->uuid('subject_morph_uuid')->nullable())->index();
                $binary($table->uuid('causer_morph_uuid')->nullable())->index();
                $binary($table->uuid('api_key_id')->nullable())->index();
                $binary($table->uuid('api_key_created_by')->nullable())->index();
                $table->boolean('is_erasure_record')->default(false)->index();
                $table->unsignedBigInteger('chain_position')->nullable();
                $table->dateTime('previous_created_at')->nullable();
                // SQLite refuses ADD of a STORED generated column; virtualAs works and still
                // backs the unique (chain_partition, chain_position) index audit:check expects.
                $chainPartition = $binary($table->string('chain_partition', 64)->nullable());

                if (Schema::getConnection()->getDriverName() === 'sqlite') {
                    $chainPartition->virtualAs("coalesce(chain_key, '')");
                } else {
                    $chainPartition->storedAs("coalesce(chain_key, '')");
                }

                // MySQL commits DDL per statement; a retry skips columns already present.
                foreach ($existingColumns as $column) {
                    $table->removeColumn($column);
                }
            });
        }

        Schema::table('activity_log', function (Blueprint $table): void {
            $table->string('content_hash', 255)->nullable()->change();
            $table->string('previous_hash', 255)->nullable()->change();
            $table->string('personal_digest', 255)->nullable()->change();
            $table->string('personal_salt', 64)->nullable()->change();
        });

        if (! Schema::hasIndex('activity_log', ['schema_version', 'id'])) {
            Schema::table('activity_log', static function (Blueprint $table): void {
                $table->index(['schema_version', 'id'], 'activity_log_schema_version_id');
            });
        }

        if (! Schema::hasIndex('activity_log', ['anonymised_at'])) {
            Schema::table('activity_log', static function (Blueprint $table): void {
                $table->index('anonymised_at');
            });
        }

        $this->renameMorphIndexes();

        if (! Schema::hasIndex('activity_log', ['chain_partition', 'chain_position'], 'unique')) {
            Schema::table('activity_log', static function (Blueprint $table): void {
                $table->unique(['chain_partition', 'chain_position'], 'activity_log_chain_position_unique');
            });
        }
    }

    /**
     * Pre-rc.1 seals have content_hash without chain_position. The rc.1 hash payload includes
     * position fields, so those digests cannot verify; clear them so audit:seal can rebuild.
     */
    private function clearIncompleteLegacySeals(): void
    {
        if (! Schema::hasTable('activity_log') || ! Schema::hasColumn('activity_log', 'chain_position')) {
            return;
        }

        DB::table('activity_log')
            ->whereNotNull('content_hash')
            ->whereNull('chain_position')
            ->update([
                'content_hash' => null,
                'previous_hash' => null,
                'personal_digest' => null,
                'personal_salt' => null,
            ]);
    }

    private function renameMorphIndexes(): void
    {
        $indexes = collect(Schema::getIndexes('activity_log'));

        if ($indexes->contains(static fn (array $index): bool => $index['name'] === 'subject')) {
            Schema::table('activity_log', static function (Blueprint $table): void {
                $table->dropIndex('subject');
                $table->index(['subject_type', 'subject_id'], 'activity_log_subject');
            });
        }

        if ($indexes->contains(static fn (array $index): bool => $index['name'] === 'causer')) {
            Schema::table('activity_log', static function (Blueprint $table): void {
                $table->dropIndex('causer');
                $table->index(['causer_type', 'causer_id'], 'activity_log_causer');
            });
        }
    }

    private function expandSettings(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        Schema::table('settings', function (Blueprint $table): void {
            $table->string('scope_id', 64)->default('')->change();
            $table->string('encryption', 255)->nullable()->change();
        });
    }

    private function expandOutbound(): void
    {
        if (Schema::hasTable('webhook_endpoint_secrets')) {
            Schema::table('webhook_endpoint_secrets', function (Blueprint $table): void {
                $table->string('scheme', 64)->default('v1')->change();
                $table->text('key_ref')->nullable()->change();
            });
        }

        if (Schema::hasTable('webhook_delivery_attempts')) {
            Schema::table('webhook_delivery_attempts', function (Blueprint $table): void {
                $table->text('signature_schemes')->change();
            });
        }
    }

    private function expandOidc(): void
    {
        if (! Schema::hasTable('user_identities')) {
            return;
        }

        Schema::table('user_identities', function (Blueprint $table): void {
            $table->text('name_at_link')->nullable()->change();
            $table->text('preferred_username_at_link')->nullable()->change();
        });
    }
};
