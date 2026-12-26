<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;

/** Commits the one-time webhook encryption cutover only after Outbound validates the result. */
final class UpgradeOutboundCommand extends Command
{
    private const LEGACY_ENCRYPTION_SETTING = 'outbound.encryption.should_accept_legacy';

    private const ROW_BOUND_ENCRYPTION_STEP = 'outbound-row-bound-encryption';

    protected $signature = 'excubia:upgrade-outbound';

    protected $description = 'Convert stored webhook encryption once and verify Outbound deployment readiness';

    public function handle(ConnectionInterface $connection): int
    {
        if (Config::boolean(self::LEGACY_ENCRYPTION_SETTING)) {
            $this->error('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and clear the configuration cache before running this upgrade.');

            return self::FAILURE;
        }

        $startingTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // Claim the step before enabling compatibility so parallel upgrades cannot both use it.
            $shouldConvertLegacy = $connection->table('upgrade_steps')->insertOrIgnore(['name' => self::ROW_BOUND_ENCRYPTION_STEP]) === 1;

            $this->info('Running outbound:reencrypt…');
            Config::set(self::LEGACY_ENCRYPTION_SETTING, $shouldConvertLegacy);
            try {
                $exitCode = $this->call('outbound:reencrypt');
            } finally {
                Config::set(self::LEGACY_ENCRYPTION_SETTING, false);
            }

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }

            $this->info('Running outbound:check…');
            $exitCode = $this->call('outbound:check');
            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }

            $connection->commit();

            return self::SUCCESS;
        } finally {
            if ($connection->transactionLevel() > $startingTransactionLevel) {
                $connection->rollBack();
            }
        }
    }
}
