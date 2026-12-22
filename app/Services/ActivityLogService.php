<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Builds the filtered, newest-first activity log query of the activity log page.
 *
 * Organisation and project visibility apply before filtering and pagination. A deleted project's
 * final activity links to the people entitled to see its history when it was deleted.
 *
 * Morph ids are `string(64)` (fleet): comparisons to bigint primary keys cast to text so
 * PostgreSQL accepts the join (MySQL and SQLite coerce silently).
 */
class ActivityLogService
{
    public function __construct(private EffectivePermissionResolverService $permissions) {}

    /** @param list<string> $identifiers
     * @return Builder<User>
     */
    public function filterUsers(array $identifiers, User $viewer): Builder
    {
        return User::query()->withTrashed()->visibleTo($viewer)->whereIn('public_id', $identifiers);
    }

    /**
     * @param  array{search: string, user_ids: list<string>, event: string, log_name: string, date_from: string, date_to: string}  $filters
     * @return Builder<Activity>
     */
    public function filteredQuery(array $filters, User $viewer): Builder
    {
        $query = Activity::query()->useWritePdo()
            ->with(['causer', 'subject'])
            ->latest('id');

        if (! $this->permissions->isActorSuperAdmin($viewer)) {
            $this->restrictToOrganisation($query, $viewer);
        }

        if ($filters['user_ids'] !== []) {
            $query->where('causer_type', (new User)->getMorphClass())
                ->whereIn('causer_id', $this->filterUsers($filters['user_ids'], $viewer)->pluck('id')->map(strval(...))->all());
        }

        if ($filters['event'] !== '') {
            $query->forEvent($filters['event']);
        }

        if ($filters['log_name'] !== '') {
            $query->inLog($filters['log_name']);
        }

        if ($filters['date_from'] !== '') {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if ($filters['date_to'] !== '') {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        if ($filters['search'] !== '') {
            $operator = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $term = '%'.$filters['search'].'%';

            $query->where(function (Builder $inner) use ($operator, $term): void {
                $inner->where('description', $operator, $term)
                    ->orWhere('subject_type', $operator, $term)
                    ->orWhere('event', $operator, $term);
            });
        }

        return $query;
    }

    /** @param Builder<Activity> $query */
    private function restrictToOrganisation(Builder $query, User $viewer): void
    {
        $organisationId = $viewer->organisation_id;

        if ($organisationId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $visibleProjects = Project::query()->visibleTo($viewer);
        $visibleProjectIds = (clone $visibleProjects)->select('id');
        $castType = match ($query->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'CHAR',
            default => 'TEXT',
        };
        $cast = "CAST(id AS {$castType})";
        $projectType = (new Project)->getMorphClass();
        $exceptionType = (new ExceptionGroup)->getMorphClass();
        $findingType = (new Finding)->getMorphClass();
        $visibleProjectPublicIds = (clone $visibleProjects)->selectRaw("CAST(public_id AS {$castType})");
        $projectSubjects = $visibleProjects->selectRaw($cast);
        $deletionSubjects = Activity::query()->from('activity_log as deletion')
            ->join('deleted_project_activity_viewers as snapshot', 'snapshot.activity_id', '=', 'deletion.id')
            ->where('deletion.organisation_id', $organisationId)->where('deletion.event', 'deleted')
            ->where('deletion.subject_type', $projectType)->where('snapshot.user_id', $viewer->id)
            ->select('deletion.subject_id');

        $query->where('organisation_id', $organisationId)
            ->where(fn (Builder $visible) => $visible->whereNull('subject_type')
                ->orWhereNotIn('subject_type', [$projectType, $exceptionType, $findingType])
                ->orWhere(fn (Builder $projects) => $projects->where('subject_type', $projectType)
                    ->where(fn (Builder $subjects) => $subjects->whereIn('subject_id', $projectSubjects)
                        ->orWhereIn('subject_id', $deletionSubjects)))
                // New events retain their project boundary after the item is pruned.
                ->orWhere(fn (Builder $items) => $items->whereIn('subject_type', [$exceptionType, $findingType])
                    ->whereIn('properties->project_public_id', $visibleProjectPublicIds))
                ->orWhere(fn (Builder $exceptions) => $exceptions->where('subject_type', $exceptionType)
                    ->whereIn('subject_id', ExceptionGroup::query()->whereIn('project_id', $visibleProjectIds)->selectRaw($cast)))
                ->orWhere(fn (Builder $findings) => $findings->where('subject_type', $findingType)
                    ->whereIn('subject_id', Finding::query()->whereIn('project_id', $visibleProjectIds)->selectRaw($cast))))
            ->with(['causer' => fn (MorphTo $relation) => $relation->constrain([
                User::class => fn (Builder $users) => $users->whereIn('id', User::query()->inOrganisation($organisationId)->select('id')),
            ])]);
    }
}
