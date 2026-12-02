<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organisation;
use Spatie\Permission\DefaultTeamResolver;

/**
 * Resolves the installation's provisioned team for ordinary requests and commands.
 * The Access team context may select an explicit team for a verified operation.
 */
class OrganisationTeamResolverService extends DefaultTeamResolver
{
    protected int|string|null $teamId = Organisation::DEFAULT_ID;
}
