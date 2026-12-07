<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PruneRowsAction;
use App\Models\BrowserSession;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/** Deletes expired session metadata and revocations outside their retention window. */
class PruneBrowserSessionsCommand extends Command
{
    protected $signature = 'excubia:prune-browser-sessions {--dry-run : Count rows without deleting them}';

    protected $description = 'Prune expired browser session records and old revocations';

    public function handle(PruneRowsAction $pruneRows): int
    {
        $now = Date::now();
        $revokedBefore = $now->copy()->subMinutes(Config::integer('session.absolute_lifetime'));
        $expired = BrowserSession::query()->where(function (Builder $query) use ($now, $revokedBefore): void {
            $query->where(function (Builder $query) use ($now): void {
                $query->whereNull('revoked_at')->where('expires_at', '<=', $now);
            })->orWhere('revoked_at', '<=', $revokedBefore);
        });

        if ($this->option('dry-run')) {
            $this->info("Would prune {$expired->count()} browser session records.");

            return self::SUCCESS;
        }

        $deleted = $pruneRows->execute($expired->toBase());
        $this->info("Pruned {$deleted} browser session records.");

        return self::SUCCESS;
    }
}
