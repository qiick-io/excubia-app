<?php

declare(strict_types=1);

namespace App\Data;

/** What one `audit:prune` run did. */
final readonly class ActivityPurgeResultData
{
    /** @param  int|null  $deletedRows  null when the run did not report its counts */
    public function __construct(public ?int $deletedRows, public bool $isOverLimit) {}

    /**
     * shortcut: qiick/laravel-audit only prints its result, replace this with the typed result of 1.0.0-rc.7.
     */
    public static function fromCommandOutput(string $output): self
    {
        $hasCounts = preg_match('/Purged (\d+) general rows and (\d+) security rows/', $output, $counts) === 1;

        return new self($hasCounts ? (int) $counts[1] + (int) $counts[2] : null, str_contains($output, 'above its cap'));
    }
}
