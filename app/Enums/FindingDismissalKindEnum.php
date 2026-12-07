<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a user has chosen to silence a finding. */
enum FindingDismissalKindEnum: string
{
    case AcceptedRisk = 'accepted_risk';
    case FalsePositive = 'false_positive';
    case FixedElsewhere = 'fixed_elsewhere';
}
