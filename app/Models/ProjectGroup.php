<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ProjectPerimeterService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Qiick\Audit\Concerns\LogsActivityTrait;

/**
 * Named group of projects (#252), generic on purpose: a client, a team, a product line or an
 * environment. It scopes the dashboard and the alert filters; a project may sit in several groups.
 * Linked to user groups, it grants their members access to its projects (#253).
 *
 * @property int $id
 * @property string $public_id
 * @property string $organisation_id
 * @property string $name
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'description'])]
class ProjectGroup extends Model
{
    use HasUuids, LogsActivityTrait;

    protected $attributes = ['organisation_id' => Organisation::DEFAULT_ID];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_group_project')->withTimestamps();
    }

    /** Whether retiring this scope would revoke project grants. */
    public function hasAccessGrants(): bool
    {
        return $this->getConnection()->table('resource_grants')
            ->where('organisation_id', $this->organisation_id)
            ->where('resource_type', ProjectPerimeterService::PROJECT)
            ->where('scope_kind', 'project-group')->where('scope_public_id', $this->public_id)
            ->whereNull('revoked_at')->exists();
    }

    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return self::query()->where('organisation_id', getPermissionsTeamId())
            ->where($field ?? $this->getRouteKeyName(), $value)->first();
    }
}
