<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\IngestRejection;
use App\Models\Project;
use App\Models\ProjectIngestRejection;
use Illuminate\Support\Facades\Date;

/**
 * Counts one rejected push (#117) in its hour, atomically, on SQLite, MySQL and PostgreSQL. Only
 * the endpoint, the status and a reason are stored: never the body or the token. A push whose
 * token named a project is also counted for that project, for its page and its alert.
 */
class RecordIngestRejectionAction
{
    public function execute(string $endpoint, int $status, string $reason, ?Project $project = null): void
    {
        $row = [
            'endpoint' => $endpoint,
            'status' => $status,
            'reason' => mb_substr($reason, 0, 100),
            'bucket' => Date::now()->utc()->startOfHour(),
            'count' => 1,
        ];

        IngestRejection::query()->toBase()->upsert(
            [$row],
            ['endpoint', 'status', 'reason', 'bucket'],
            ['count' => (new IngestRejection)->getConnection()->raw('ingest_rejections.count + 1')],
        );

        if ($project === null) {
            return;
        }

        ProjectIngestRejection::query()->toBase()->upsert(
            [['project_id' => $project->id, ...$row]],
            ['project_id', 'endpoint', 'status', 'reason', 'bucket'],
            ['count' => (new ProjectIngestRejection)->getConnection()->raw('project_ingest_rejections.count + 1')],
        );
    }
}
