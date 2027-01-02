<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * One-time upgrade step for activity_log rows sealed before laravel-audit rc.1.
 *
 * Those rows keep content_hash without chain_position. The rc.1 content payload includes
 * chain_position and previous_created_at, so the hashes cannot verify and keyed=false does
 * not help. Capture each chain's head hash before the schema expand clears them, write a
 * legacy_chain_checkpoint activity row, then seal and verify under the keyed default.
 */
class LegacyAuditChainCheckpointService
{
    /** audit:verify exits 1 when it finished and found breaks or gaps that await review. */
    private const int VERIFY_FINDINGS_EXIT_CODE = 1;

    /** audit:verify exits 2 when it finished and only chain initialisations await review (laravel-audit rc.17). */
    private const int VERIFY_INITIALISATIONS_EXIT_CODE = 2;

    public const string CHECKPOINT_EVENT = 'legacy_chain_checkpoint';

    public const string CHECKPOINT_LOG_NAME = 'audit';

    /** The audit rows one page of the head scan holds. */
    private const int HEAD_SCAN_PAGE_SIZE = 1000;

    /**
     * Head of each chain still carrying a pre-rc.1 seal (hash set, position missing).
     *
     * @return list<array{chain_key: string|null, public_id: string, content_hash: string}>
     */
    public function captureHeads(): array
    {
        if (! $this->hasActivityLogTable() || ! Schema::hasColumn('activity_log', 'content_hash')) {
            return [];
        }

        $hasChainPosition = Schema::hasColumn('activity_log', 'chain_position');
        $hasChainKey = Schema::hasColumn('activity_log', 'chain_key');
        $hasPublicId = Schema::hasColumn('activity_log', 'public_id');

        $query = DB::table('activity_log')->whereNotNull('content_hash');

        if ($hasChainPosition) {
            $query->whereNull('chain_position');
        }

        $columns = ['id', 'content_hash'];

        if ($hasChainKey) {
            $columns[] = 'chain_key';
        }

        if ($hasPublicId) {
            $columns[] = 'public_id';
        }

        $heads = [];

        // Descending ID pages keep the chain order (newest row first is each chain's head) without
        // loading an old install's whole audit log at once.
        foreach ($query->select($columns)->lazyByIdDesc(self::HEAD_SCAN_PAGE_SIZE, 'id') as $row) {
            $chainKey = $hasChainKey && is_string($row->chain_key ?? null) ? $row->chain_key : null;
            $mapKey = $chainKey ?? '';

            if (isset($heads[$mapKey])) {
                continue;
            }

            // whereNotNull('content_hash') already dropped nulls; drivers return a string.
            /** @var string $contentHash */
            $contentHash = $row->content_hash;
            /** @var int|string $rowId */
            $rowId = $row->id;
            $publicId = $hasPublicId && is_string($row->public_id ?? null)
                ? $row->public_id
                : (string) $rowId;

            $heads[$mapKey] = [
                'chain_key' => $chainKey,
                'public_id' => $publicId,
                'content_hash' => $contentHash,
            ];
        }

        return array_values($heads);
    }

    /**
     * Capture heads, write the checkpoint, and clear incomplete seals.
     *
     * The rc.1 schema migration calls this so migrate-only paths (Docker entrypoint)
     * keep the pre-rc.1 head hashes. Idempotent when the checkpoint row already exists.
     */
    public function checkpointAndClearIncompleteSeals(): void
    {
        if (! $this->hasActivityLogTable()) {
            return;
        }

        $heads = $this->captureHeads();
        $clearedRows = $this->clearIncompleteSeals();

        if ($heads !== [] || $clearedRows > 0) {
            $this->writeCheckpointWhenMissing($heads, $clearedRows, 'migrate');
        }
    }

    /**
     * Clear leftover incomplete seals if any remain, then seal and verify under the keyed chain.
     * Historical gaps and chain initialisations that await a trusted review do not stop the
     * upgrade: they are returned, by chain, so the operator can review them. A break still throws.
     *
     * @param  list<array{chain_key: string|null, public_id: string, content_hash: string}>  $heads
     * @return array{reviews: array<string, list<array{organisation_id: ?string, first_position: int, last_position: int, predates_retention_floors: bool}>>, initialisations: array<string, list<array{organisation_id: ?string, sequence: int, created_at: string}>>}
     */
    public function finishAfterSchemaExpand(array $heads = []): array
    {
        $nothingToReview = ['reviews' => [], 'initialisations' => []];

        if (! $this->hasActivityLogTable()) {
            return $nothingToReview;
        }

        $clearedRows = $this->clearIncompleteSeals();

        if ($heads !== [] || $clearedRows > 0) {
            $this->writeCheckpointWhenMissing($heads, $clearedRows, 'upgrade');
        }

        if (Artisan::call('audit:seal') !== 0) {
            $sealOutput = trim((string) Artisan::output());

            throw new RuntimeException($sealOutput !== '' ? $sealOutput : 'audit:seal failed during the legacy chain checkpoint.');
        }

        // The public report of audit:verify: the package keeps its verifier internal.
        $verifyExitCode = Artisan::call('audit:verify', ['--json' => true]);

        if ($verifyExitCode === 0) {
            return $nothingToReview;
        }

        $verifyOutput = trim((string) Artisan::output());
        $report = json_decode($verifyOutput, true);

        // Only exits 1 and 2 are a completed verification: any other code is a crash, whatever it printed.
        if (! in_array($verifyExitCode, [self::VERIFY_FINDINGS_EXIT_CODE, self::VERIFY_INITIALISATIONS_EXIT_CODE], true)) {
            throw new RuntimeException("audit:verify exited {$verifyExitCode} after the legacy chain checkpoint: {$verifyOutput}");
        }

        if (is_array($report) && ($report['breaks'] ?? null) === [] && is_array($report['reviews'] ?? null)) {
            /** @var array<string, list<array{organisation_id: ?string, first_position: int, last_position: int, predates_retention_floors: bool}>> $reviews the documented audit:verify --json format */
            $reviews = $report['reviews'];
            $initialisations = $this->pendingInitialisations($report['initialisations'] ?? []);

            if ($reviews !== [] || $initialisations !== []) {
                return ['reviews' => $reviews, 'initialisations' => $initialisations];
            }
        }

        throw new RuntimeException($verifyOutput !== '' ? $verifyOutput : 'audit:verify failed after the legacy chain checkpoint.');
    }

    /**
     * @param  mixed  $initialisations  the documented `initialisations` key of audit:verify --json
     * @return array<string, list<array{organisation_id: ?string, sequence: int, created_at: string}>>
     */
    private function pendingInitialisations(mixed $initialisations): array
    {
        if (! is_array($initialisations)) {
            return [];
        }

        $pending = [];

        /** @var array<string, list<array{organisation_id: ?string, sequence: int, created_at: string, is_acknowledged: bool}>> $initialisations */
        foreach ($initialisations as $chainName => $records) {
            foreach ($records as $record) {
                if (! $record['is_acknowledged']) {
                    $pending[$chainName][] = ['organisation_id' => $record['organisation_id'], 'sequence' => $record['sequence'], 'created_at' => $record['created_at']];
                }
            }
        }

        return $pending;
    }

    public function clearIncompleteSeals(): int
    {
        if (! Schema::hasColumn('activity_log', 'chain_position')) {
            return 0;
        }

        return DB::table('activity_log')
            ->whereNotNull('content_hash')
            ->whereNull('chain_position')
            ->update([
                'content_hash' => null,
                'previous_hash' => null,
                'personal_digest' => null,
                'personal_salt' => null,
            ]);
    }

    /**
     * @param  list<array{chain_key: string|null, public_id: string, content_hash: string}>  $heads
     */
    private function writeCheckpointWhenMissing(array $heads, int $clearedRows, string $source): void
    {
        $alreadyWritten = DB::table('activity_log')
            ->where('log_name', self::CHECKPOINT_LOG_NAME)
            ->where('event', self::CHECKPOINT_EVENT)
            ->exists();

        if ($alreadyWritten) {
            return;
        }

        activity(self::CHECKPOINT_LOG_NAME)
            ->event(self::CHECKPOINT_EVENT)
            ->withProperties([
                'source' => $source,
                'cleared_sealed_rows' => $clearedRows,
                'legacy_heads' => $heads,
            ])
            ->log('Recorded pre-rc.1 audit chain heads before resealing under the keyed chain.');
    }

    private function hasActivityLogTable(): bool
    {
        return Schema::hasTable('activity_log');
    }
}
