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

        if (! $project instanceof Project || $project->push_token_hash === null) {
            return null;
        }

        // The package cache key includes the bucket and key, so put the operation in the bucket too.
        return 'push:'.hash('sha256', implode("\n", [
            'excubia-push',
            $project->public_id,
            $project->push_token_hash,
            $request->getMethod(),
            $request->getPathInfo(),
        ]));
    }
}
