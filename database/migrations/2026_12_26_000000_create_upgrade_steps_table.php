<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tracks data cutovers independently of how often the application deploys. */
return new class extends Migration
{
    public function up(): void
    {
        $hasEncryptedWebhookData = false;
        foreach (['webhook_endpoints' => 'headers', 'webhook_endpoint_secrets' => 'secret', 'webhook_deliveries' => 'payload'] as $tableName => $column) {
            if (Schema::hasColumn($tableName, $column) && DB::table($tableName)->useWritePdo()->whereNotNull($column)->exists()) {
                $hasEncryptedWebhookData = true;

                break;
            }
        }

        Schema::create('upgrade_steps', function (Blueprint $table): void {
            $table->string('name')->primary();
        });

        // A fresh database has no legacy encryption to convert on any later upgrade.
        if (! $hasEncryptedWebhookData) {
            DB::table('upgrade_steps')->insert(['name' => 'outbound-row-bound-encryption']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('upgrade_steps');
    }
};
