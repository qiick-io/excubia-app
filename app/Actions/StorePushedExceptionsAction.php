<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ExceptionStatusEnum;
use App\Models\ExceptionGroup;
use App\Models\ExceptionOccurrence;
use App\Models\Project;
use App\Traits\AddsOnUpsertTrait;
use App\Traits\StoresPushedBatchOnceTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/**
 * Stores an exceptions batch pushed by a project (#49), grouped by fingerprint and environment
 * as `docs/exception-schema.json` asks: the count adds up and first / last seen widen, also
 * across batches. The first occurrence's message and frames are kept; the context follows the
 * latest occurrence. A resolved group reopens when it occurs again; an ignored one stays
 * ignored. A repeated `batchId` stores nothing and returns false.
 *
 * The batch's optional `release` (#106) is kept as the group's first and last release. A
 * resolved group that comes back in another release than the one it was last seen in is a
 * regression in that release (the fix shipped and did not hold); coming back in the same
 * release only reopens it, as the fix may not be deployed yet.
 *
 * Each group's count is also added to the minute of its last occurrence (#113), for the group's
 * chart: the payload has no time per occurrence.
 */
class StorePushedExceptionsAction
{
    use AddsOnUpsertTrait, StoresPushedBatchOnceTrait;

    /**
     * @param  list<array<string, mixed>>  $groups  validated by StorePushedExceptionsRequest
     * @param  string|null  $release  the batch's `exceptions.release`
     * @return bool true when the batch was new
     */
    public function execute(Project $project, string $batchId, array $groups, ?string $release = null): bool
    {
        $receivedAt = CarbonImmutable::now('UTC');

        return $this->storeOnce($project, 'exceptions', $batchId, function () use ($project, $groups, $release, $receivedAt): void {
            foreach ($groups as $group) {
                $this->add($project, $group, $release, $receivedAt);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function add(Project $project, array $group, ?string $release, CarbonImmutable $receivedAt): void
    {
        $lastSeen = CarbonImmutable::parse((string) $group['lastSeen'])->utc()->min($receivedAt);
        // A server whose clock moved back can report a first time after the last one.
        $firstSeen = CarbonImmutable::parse((string) $group['firstSeen'])->utc()->min($lastSeen);
        $context = (array) $group['context'];
        // A kind this app does not know (#169) is stored as unknown, so a newer core never loses the group.
        $kind = in_array($context['kind'], ExceptionGroup::CONTEXT_KINDS, true) ? (string) $context['kind'] : 'unknown';

        // Read first, then lock the row found by its key: a locking read of a missing row takes a
        // gap lock on MySQL, and concurrent pushes of other projects then deadlock (#195). A
        // group created concurrently fails the insert and the batch runs again (StoresPushedBatchOnceTrait).
        $found = ExceptionGroup::query()
            ->where('project_id', $project->id)
            ->where('fingerprint', (string) $group['fingerprint'])
            ->where('environment', (string) $group['environment'])
            ->value('id');
        $existing = $found === null ? null : ExceptionGroup::query()->whereKey($found)->lockForUpdate()->first([
            'id', 'project_id', 'count', 'first_seen_at', 'last_seen_at', 'context_kind', 'context_name',
            'first_release', 'last_release', 'status', 'resolved_at', 'regressed_release',
        ]);

        if ($existing === null) {
            $created = ExceptionGroup::query()->create([
                'project_id' => $project->id,
                'fingerprint' => (string) $group['fingerprint'],
                'environment' => (string) $group['environment'],
                'class' => (string) $group['class'],
                'message' => (string) $group['message'],
                'frames' => array_values((array) $group['frames']),
                'previous' => array_values((array) $group['previous']),
                'context_kind' => $kind,
                'context_name' => (string) $context['name'],
                'count' => (int) $group['count'],
                'first_seen_at' => $firstSeen,
                'last_seen_at' => $lastSeen,
                'first_release' => $release,
                'last_release' => $release,
                'status' => ExceptionStatusEnum::Open,
            ]);
            $created->openChanges()->create(['project_id' => $project->id, 'occurred_at' => Date::now(), 'delta' => 1]);
            $this->addOccurrences($created, $lastSeen, (int) $group['count']);

            return;
        }

        $isNewer = $lastSeen->gt($existing->last_seen_at);
        $isRegression = $existing->status === ExceptionStatusEnum::Resolved
            && $release !== null
            && $existing->last_release !== null
            && $release !== $existing->last_release;

        $existing->forceFill([
            'count' => ExceptionGroup::saturatedCount($existing->count, (int) $group['count']),
            'first_seen_at' => $firstSeen->lt($existing->first_seen_at) ? $firstSeen : $existing->first_seen_at,
            'last_seen_at' => $isNewer ? $lastSeen : $existing->last_seen_at,
            'context_kind' => $isNewer ? $kind : $existing->context_kind,
            'context_name' => $isNewer ? (string) $context['name'] : $existing->context_name,
            'first_release' => $existing->first_release ?? $release,
            'last_release' => $isNewer && $release !== null ? $release : ($existing->last_release ?? $release),
            ...($existing->status === ExceptionStatusEnum::Resolved ? [
                'status' => ExceptionStatusEnum::Open,
                'resolved_at' => null,
                'regressed_release' => $isRegression ? $release : null,
            ] : []),
        ])->save();

        if ($existing->wasChanged('status')) {
            $existing->openChanges()->create(['project_id' => $project->id, 'occurred_at' => Date::now(), 'delta' => 1]);
        }

        $this->addOccurrences($existing, $lastSeen, (int) $group['count']);
    }

    /**
     * Adds a batch's count to the group's minute atomically while the group is locked.
     */
    private function addOccurrences(ExceptionGroup $group, CarbonImmutable $lastSeen, int $count): void
    {
        $connection = $group->getConnection();
        ExceptionOccurrence::query()->toBase()->upsert([
            'project_id' => $group->project_id,
            'exception_group_id' => $group->id,
            'bucket' => $lastSeen->startOfMinute(),
            'count' => $count,
        ], ['exception_group_id', 'bucket'], [
            'count' => $this->addOnUpsert($connection, 'exception_occurrences', 'count', ceiling: ExceptionGroup::MAX_COUNT),
        ]);
    }
}
