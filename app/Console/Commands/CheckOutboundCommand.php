<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Attribute\AsCommand;

/** `outbound:check` passes with a warning while legacy encryption is accepted. An upgrade must stop there. */
#[AsCommand(name: 'excubia:check-outbound')]
final class CheckOutboundCommand extends Command
{
    protected $signature = 'excubia:check-outbound';

    protected $description = 'Refuse the legacy webhook encryption switch, then run outbound:check';

    public function handle(): int
    {
        if (Config::boolean('outbound.encryption.should_accept_legacy')) {
            $this->error('Finish the webhook conversion in UPGRADING.md, remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION and clear the configuration cache before running this upgrade.');

            return self::FAILURE;
        }

        return $this->call('outbound:check');
    }
}
