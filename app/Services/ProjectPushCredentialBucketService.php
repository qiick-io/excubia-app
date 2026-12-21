<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Project;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;

/** Use the authenticated push credential, including its rotation, to isolate replay records. */
final class ProjectPushCredentialBucketService implements CredentialBucketResolverContract
{
    public function bucket(Request $request): ?string
    {
        $project = $request->attributes->get('project');

        return $project instanceof Project && $project->push_token_hash !== null
            ? 'project:'.$project->public_id.':'.$project->push_token_hash
            : null;
    }
}
