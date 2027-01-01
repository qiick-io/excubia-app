<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CheckCategoryEnum;
use App\Enums\FindingEventEnum;
use App\Enums\FindingStatusEnum;
use App\Enums\SeverityEnum;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;

/**
 * Reads of the finding lifecycle (#18): whether a dismissal is active, the worst open severity,
 * the rows of the Findings tab and the findings a week brought (digest).
 */
class FindingLifecycleService
{
    public const int HISTORY_PAGE_SIZE = 20;

    /** @param Collection<int, Finding> $findings */
    public function loadSummaries(Collection $findings): void
    {
        $findings->load(['dismisser:id,first_name,last_name', 'assignee:id,public_id,first_name,last_name',
            'events' => fn ($events) => $events->reorder()->orderByDesc('occurred_at')->orderByDesc('id')
                ->limit(self::HISTORY_PAGE_SIZE + 1)->with(['healthReport:id,release', 'user:id,first_name,last_name', 'assignee:id,first_name,last_name']),
        ]);
    }

    /**
     * A dismissal is active from `dismissed_at` through `dismissed_until` (inclusive, as an
     * excubia.json ignore rule's `until`), or for good without one.
     */
    public function isDismissed(Finding $finding): bool
    {
        return $finding->dismissed_at !== null
            && ($finding->dismissed_until === null || $finding->dismissed_until->toDateString() >= Date::today()->toDateString());
    }

    /**
     * Compare the affected subject and structured check details independently of severity.
     * The hash avoids duplicating report data, and sorting makes JSON key order immaterial.
     * Runtime telemetry's observation age changes as time passes, even for the same condition.
     *
     * @param  array<string, mixed>  $issue
     */
    public function materialDetailsHash(array $issue): string
    {
        $details = (array) ($issue['details'] ?? []);

        if (in_array($issue['checkId'] ?? null, ['php-opcache', 'php-production-ini'], true)) {
            unset($details['ageMinutes']);
        }

        return hash('sha256', json_encode([$issue['subject'] ?? null, Arr::sortRecursive($details)], JSON_THROW_ON_ERROR));
    }

    /**
     * An expired snooze is visible as soon as its last day passes. The next report that sees
     * the finding closes the dismissal and sends its alert once.
     *
     * @param  array<string, mixed>  $issue
     */
    public function resurfacingReason(Finding $finding, array $issue): ?string
    {
        if ($finding->dismissed_at === null) {
            return null;
        }

        if (! $this->isDismissed($finding)) {
            return 'resurfaced: snooze expired';
        }

        $severity = SeverityEnum::from((string) $issue['severity']);

        if ($finding->dismissed_severity !== null && $severity->rank() < $finding->dismissed_severity->rank()) {
            return "resurfaced: severity increased from {$finding->dismissed_severity->value} to {$severity->value}";
        }

        if ($finding->dismissed_details_hash !== null && $finding->dismissed_details_hash !== $this->materialDetailsHash($issue)) {
            return 'resurfaced: affected details changed';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function row(Finding $finding, ?string $historyCursor = null, bool $isDetail = false): array
    {
        $events = $isDetail ? $this->historyPage($finding, $historyCursor) : $finding->events;
        $shown = $events->take(self::HISTORY_PAGE_SIZE);
        $oldest = $shown->last();
        $next = $events->count() > self::HISTORY_PAGE_SIZE && $oldest !== null ? Crypt::encryptString(json_encode([
            'finding' => $finding->public_id,
            'occurred_at' => $oldest->getRawOriginal('occurred_at'),
            'id' => $oldest->id,
        ], JSON_THROW_ON_ERROR)) : null;

        return [
            ...$finding->finding,
            'category' => CheckCategoryEnum::forCheck($finding->check_id)->value,
            'fingerprint' => $finding->fingerprint,
            'lifecycle' => $this->lifecycle($finding, $shown->reverse(), $next, $historyCursor !== null),
        ];
    }

    /** @return Collection<int, FindingEvent> */
    private function historyPage(Finding $finding, ?string $historyCursor): Collection
    {
        $query = $finding->events()->reorder()->orderByDesc('occurred_at')->orderByDesc('id');

        if ($historyCursor !== null) {
            try {
                $cursor = json_decode(Crypt::decryptString($historyCursor), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(404);
            }

            abort_unless(is_array($cursor) && ($cursor['finding'] ?? null) === $finding->public_id
                && is_string($cursor['occurred_at'] ?? null) && is_int($cursor['id'] ?? null), 404);
            $query->where(fn ($older) => $older->where('occurred_at', '<', $cursor['occurred_at'])
                ->orWhere(fn ($sameTime) => $sameTime->where('occurred_at', $cursor['occurred_at'])->where('id', '<', $cursor['id'])));
        }

        return $query->limit(self::HISTORY_PAGE_SIZE + 1)->with(['healthReport:id,release', 'user:id,first_name,last_name', 'assignee:id,first_name,last_name'])->get();
    }

    /**
     * Findings that opened or came back since `$since` and are still open and not dismissed, in
     * the order they first appeared (weekly digest).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function newSince(Project $project, CarbonInterface $since, int $limit): array
    {
        $query = $project->findings()->active()
            ->where(fn ($query) => $query->where('first_seen_at', '>=', $since)
                ->orWhereHas('events', fn ($events) => $events->whereIn('event', [FindingEventEnum::Reopened->value, FindingEventEnum::Resurfaced->value])->where('occurred_at', '>=', $since)))
            ->orderBy('first_seen_at')->orderBy('id');

        return [
            'rows' => array_values((clone $query)->limit($limit)->get(['finding'])->map(fn (Finding $finding): array => $finding->finding)->all()),
            'total' => $query->count(),
        ];
    }

    /**
     * @param  Collection<int, FindingEvent>  $events
     * @return array<string, mixed>
     */
    private function lifecycle(Finding $finding, Collection $events, ?string $next, bool $isOlderHistory): array
    {
        $isDismissed = $this->isDismissed($finding);

        return [
            'id' => $finding->public_id,
            // A resolved finding stays resolved on the tab; its dismissal still shows.
            'status' => $finding->status === FindingStatusEnum::Resolved ? 'resolved' : ($isDismissed ? 'dismissed' : 'open'),
            'firstSeenAt' => $finding->first_seen_at->toIso8601String(),
            'lastSeenAt' => $finding->last_seen_at->toIso8601String(),
            'resolvedAt' => $finding->resolved_at?->toIso8601String(),
            'reopenedCount' => $finding->reopened_count,
            'dismissal' => $isDismissed ? [
                'kind' => $finding->dismissed_kind?->value,
                'reason' => $finding->dismissed_reason,
                'until' => $finding->dismissed_until?->toDateString(),
                'by' => $finding->dismisser?->name,
                'at' => $finding->dismissed_at?->toIso8601String(),
            ] : null,
            'assignee' => $finding->assignee === null ? null : ['id' => $finding->assignee->public_id, 'name' => $finding->assignee->name],
            'olderHistoryCursor' => $next,
            'isOlderHistory' => $isOlderHistory,
            'history' => $events->map(fn (FindingEvent $event): array => [
                'event' => $event->event->value,
                'occurredAt' => $event->occurred_at->toIso8601String(),
                'release' => $event->healthReport?->release,
                'by' => $event->user?->name,
                'dismissalKind' => $event->dismissal_kind?->value,
                'reason' => $event->reason,
                'until' => $event->until?->toDateString(),
                'assignee' => $event->assignee?->name,
            ])->values()->all(),
        ];
    }
}
