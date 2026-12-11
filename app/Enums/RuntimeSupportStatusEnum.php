<?php

declare(strict_types=1);

namespace App\Enums;

/** Support statuses shown on the runtime badge and accepted by the Fleet filter. */
enum RuntimeSupportStatusEnum: string
{
    case Supported = 'supported';
    case Ending = 'ending';
    case Ended = 'ended';
    case Unknown = 'unknown';

    public const ENDING_SOON_DAYS = 180;
}
