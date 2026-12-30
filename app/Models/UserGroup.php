<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Groups\UserGroup as AccessUserGroup;
use Qiick\Audit\Concerns\LogsActivityTrait;
use Qiick\Audit\Models\Activity as AuditActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Named group of users that carries roles. Every member inherits the group's roles, and also
 * sees the projects of the project groups linked to the group (#253), admin-only ones included.
 * Fleet Access owns the group identity, live memberships, role assignments and lifecycle.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable(['name', 'description'])]
class UserGroup extends AccessUserGroup
{
    use LogsActivityTrait;

    /** @var array<string, mixed> */
    protected $attributes = ['organisation_id' => Organisation::DEFAULT_ID, 'is_instance' => false];

    /**
     * The team is selected by the authenticated application, never by the route value.
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            return null;
        }

        $team = getPermissionsTeamId();
        $actor = auth()->user();
        $query = self::query()->where(function ($groups) use ($team, $actor): void {
            $groups->forOrganisation(is_string($team) ? $team : null);

            if ($actor instanceof User && app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor)) {
                $groups->orWhere(fn ($instance) => $instance->whereNull('organisation_id')->where('is_instance', true));
            }
        });

        return $query->where('public_id', strtolower($value))->first();
    }

    /**
     * Soft-deleted groups for trash restore / force-delete: same organisation and
     * instance perimeter as the live binder, public_id only (404 outside the boundary).
     * PostgreSQL rejects malformed values when comparing them to the UUID column.
     */
    public static function resolveTrashedForActor(string $publicId, ?User $actor): ?self
    {
        if (! Str::isUuid($publicId)) {
            return null;
        }

        $team = getPermissionsTeamId();
        $query = self::query()->onlyTrashed()->where(function ($groups) use ($team, $actor): void {
            $groups->forOrganisation(is_string($team) ? $team : null);

            if ($actor instanceof User && app(EffectivePermissionResolver::class)->isActorSuperAdmin($actor)) {
                $groups->orWhere(fn ($instance) => $instance->whereNull('organisation_id')->where('is_instance', true));
            }
        });

        return $query->where('public_id', strtolower($publicId))->first();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->auditActivityLogOptions()->logExcept(['id']);
    }

    /** Keep the group reference available after the subject has been deleted. */
    public function beforeActivityLogged(AuditActivity $activity): void
    {
        $activity->properties = ($activity->properties ?? collect())->put('public_id', $this->public_id);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        /** @var BelongsToMany<User, $this> $members */
        $members = $this->members();

        return $members;
    }

    /**
     * Read projection for the group drawer. WriteResourceGrantAction owns changes.
     *
     * @return BelongsToMany<ProjectGroup, $this>
     */
    public function projectGroups(): BelongsToMany
    {
        return $this->belongsToMany(ProjectGroup::class, 'resource_grants', 'user_group_id', 'scope_public_id', 'id', 'public_id')
            ->wherePivot('source', 'excubia.project-group')->wherePivot('effect', 'allow')->wherePivotNull('revoked_at')
            ->whereColumn('resource_grants.organisation_id', 'project_groups.organisation_id');
    }
}
