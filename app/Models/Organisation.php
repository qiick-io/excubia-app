<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The durable access boundary. Current Excubia installations provision one organisation.
 */
class Organisation extends Model
{
    use HasUuids;

    public const string DEFAULT_ID = '019a0000-0000-7000-8000-000000000001';
}
