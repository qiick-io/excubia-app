<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Pushes of one hour of one project, accepted by token but rejected by one endpoint with one
 * status and reason (413 or 422), counted by RecordIngestRejectionAction for the project page and
 * the System page. Holds no body, token or value.
 *
 * @property int $id
 * @property int $project_id
 * @property string $endpoint
 * @property int $status
 * @property string $reason
 * @property Carbon $bucket
 * @property int $count
 */
#[Fillable(['project_id', 'endpoint', 'status', 'reason', 'bucket', 'count'])]
class ProjectIngestRejection extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'status' => 'integer',
            'bucket' => 'datetime',
            'count' => 'integer',
        ];
    }
}
