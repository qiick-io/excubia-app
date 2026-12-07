<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\FindingDismissalKindEnum;
use Carbon\CarbonInterface;

/** A user's decision to dismiss a finding, optionally through an inclusive last day. */
final readonly class FindingDismissalData
{
    public function __construct(
        public FindingDismissalKindEnum $kind,
        public string $reason,
        public ?CarbonInterface $until = null,
    ) {}
}
