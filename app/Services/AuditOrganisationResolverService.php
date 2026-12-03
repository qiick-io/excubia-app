<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Qiick\Audit\Contracts\OrganisationResolverContract;

/** Attributes activity to its subject's boundary before considering the person who acted. */
class AuditOrganisationResolverService implements OrganisationResolverContract
{
    public function resolve(?Model $subject, ?Model $causer): ?string
    {
        if ($subject instanceof User) {
            return $this->userOrganisation($subject);
        }

        if ($subject instanceof Organisation) {
            return $subject->id;
        }

        $attributes = $subject?->getAttributes() ?? [];

        if (array_key_exists('organisation_id', $attributes)) {
            return is_string($attributes['organisation_id']) ? $attributes['organisation_id'] : null;
        }

        if (isset($attributes['project_id'])) {
            $organisation = Project::query()->useWritePdo()->whereKey($attributes['project_id'])->value('organisation_id');

            return is_string($organisation) ? $organisation : null;
        }

        return $causer instanceof User ? $this->userOrganisation($causer) : null;
    }

    private function userOrganisation(User $user): ?string
    {
        $organisations = $user->principal()->useWritePdo()->distinct()->pluck('organisation_id');
        $currentTeam = getPermissionsTeamId();

        if (is_string($currentTeam) && $organisations->containsStrict($currentTeam)) {
            return $currentTeam;
        }

        if ($organisations->isEmpty() && $user->wasRecentlyCreated) {
            // The created activity listener runs before the app provisions the member's principal.
            return is_string($currentTeam) ? $currentTeam : Organisation::DEFAULT_ID;
        }

        return $organisations->count() === 1 ? $organisations->first() : null;
    }
}
