<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ErasureRequest;
use App\Services\ErasureOrchestratorService;
use Illuminate\Console\Command;

/**
 * Retries the user erasures (#381) left `pending`, `running` (a crashed worker) or `failed`,
 * from their snapshots. A case whose snapshot no longer decrypts is skipped and listed on every
 * run (the command then fails): it needs an admin, not a retry. `--dry-run` writes nothing. Scheduled hourly on one server; prints case ids and counts, never personal data.
 */
class ResumeErasuresCommand extends Command
{
    protected $signature = 'excubia:resume-erasures {--dry-run : List the cases that would be resumed, change nothing}';

    protected $description = 'Resume interrupted or failed user erasures';

    /** The erasure requests one ID page of a run holds. */
    private const int REQUEST_PAGE_SIZE = 100;

    public function handle(ErasureOrchestratorService $erasure): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        // ID pages, oldest first (IDs follow the request order): a backlog never loads at once, and
        // a request that completes on the way does not shift the pages.
        $openRequests = ErasureRequest::query()
            ->where('status', '!=', ErasureRequest::STATUS_COMPLETED)
            ->where(fn ($query) => $query->whereNull('last_error_code')->orWhere('last_error_code', '!=', ErasureRequest::ERROR_SNAPSHOT_UNREADABLE))
            ->lazyById(self::REQUEST_PAGE_SIZE);
        $count = 0;
        $failedCount = 0;

        foreach ($openRequests as $openRequest) {
            $count++;

            if (! $erasure->run($openRequest, $isDryRun)) {
                $failedCount++;
                $this->components->warn("Erasure {$openRequest->id} failed: {$openRequest->last_error_code}");
            }
        }

        $verb = $isDryRun ? 'Would resume' : 'Resumed';
        $this->components->info("{$verb} {$count} erasures, {$failedCount} failed.");

        // Never retried, so listed on every run until an admin acts (case ids only).
        $hasUnreadable = false;

        foreach (ErasureRequest::query()
            ->where('status', '!=', ErasureRequest::STATUS_COMPLETED)
            ->where('last_error_code', ErasureRequest::ERROR_SNAPSHOT_UNREADABLE)
            ->select('id')
            ->lazyById(self::REQUEST_PAGE_SIZE) as $unreadable) {
            $hasUnreadable = true;
            $this->components->error("Erasure {$unreadable->id} cannot read its snapshot (APP_KEY changed?): it needs an admin.");
        }

        return $failedCount === 0 && ! $hasUnreadable ? self::SUCCESS : self::FAILURE;
    }
}
