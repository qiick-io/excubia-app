<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ExceptionGroup;
use App\Services\FixSuggestionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An exception group for the project page (#26): the masked message, the frames with relative
 * paths, the context, the counts and status, the first, last and regressed release (#106), and
 * a ready prompt to fix it, and who is on it (#254; `assignee` loaded by the caller).
 *
 * @mixin ExceptionGroup
 */
class ExceptionGroupResource extends JsonResource
{
    /** Columns for the compact tool response. The stack and assignee belong to the web view. */
    public const array SUMMARY_COLUMNS = [
        'exception_groups.id', 'exception_groups.public_id', 'environment', 'class', 'message', 'context_kind', 'context_name',
        'count', 'first_seen_at', 'last_seen_at', 'first_release', 'last_release', 'regressed_release',
        'status', 'resolved_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ExceptionGroup $group */
        $group = $this->resource;

        return [
            ...$this->summary(),
            'fingerprint' => $group->fingerprint,
            'frames' => $group->frames,
            'previous' => $group->previous,
            'assignee' => $group->assignee === null ? null : ['id' => $group->assignee->public_id, 'name' => $group->assignee->name],
            'fix' => app(FixSuggestionService::class)->forException($group),
        ];
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        /** @var ExceptionGroup $group */
        $group = $this->resource;

        return [
            'id' => $group->public_id,
            'environment' => $group->environment,
            'class' => $group->class,
            'message' => $group->message,
            'context' => ['kind' => $group->context_kind, 'name' => $group->context_name],
            'count' => $group->count,
            'first_seen_at' => $group->first_seen_at->toIso8601String(),
            'last_seen_at' => $group->last_seen_at->toIso8601String(),
            'first_release' => $group->first_release,
            'last_release' => $group->last_release,
            'regressed_release' => $group->regressed_release,
            'status' => $group->status->value,
            'resolved_at' => $group->resolved_at?->toIso8601String(),
        ];
    }
}
