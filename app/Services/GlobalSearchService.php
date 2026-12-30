<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\GlobalSearchResultData;
use App\Enums\FindingStatusEnum;
use App\Enums\SeverityEnum;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;

/**
 * Finds records by name for the command palette (#274, app-ui optional pattern
 * `command-palette`, provider contract). Every group goes through the same access rules as its
 * index page, so the palette never reveals a record the user could not open: projects, their
 * exceptions and findings through the project policy's `viewAny` and `Project::visibleTo()`;
 * project groups, users, groups and roles through their policies' `viewAny`. Each group selects
 * only display columns (names, an email), never a token, hash or secret.
 *
 * Within a group a name that starts with the query comes first, then one with a word that starts
 * with it, then any other match (relevance()), as the palette ranks.
 */
final class GlobalSearchService
{
    /** Results per group: enough to pick from, small enough to read at a glance. */
    public const int LIMIT_PER_GROUP = 6;

    /**
     * @return array<string, list<GlobalSearchResultData>> Group type (`projects`, `users`, …) => results; empty groups left out
     */
    public function search(User $user, string $query): array
    {
        // ponytail: `%` and `_` typed in the query act as wildcards (SQLite has no default LIKE
        // escape). They only widen the match inside what the user may see; escape them with a
        // per-driver ESCAPE clause if exact matching of those characters is ever needed.
        $pattern = "%{$query}%";
        $canViewProjects = $user->can('viewAny', Project::class);
        $groups = [
            'projects' => $canViewProjects ? $this->projects($user, $query, $pattern) : [],
            'exceptions' => $canViewProjects ? $this->exceptionGroups($user, $pattern) : [],
            'findings' => $canViewProjects ? $this->findings($user, $pattern) : [],
            'projectGroups' => $user->can('viewAny', ProjectGroup::class) ? $this->projectGroups($user, $query, $pattern) : [],
            'users' => $user->can('viewAny', User::class) ? $this->users($user, $query, $pattern) : [],
            'groups' => $user->can('viewAny', UserGroup::class) ? $this->userGroups($user, $query, $pattern) : [],
            'roles' => $user->can('viewAny', Role::class) ? $this->roles($user, $query, $pattern) : [],
        ];

        return array_filter($groups, fn (array $results): bool => $results !== []);
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function projects(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(Project::query(), $search, 'name', 'slug')
            ->visibleTo($user)
            ->where(fn (Builder $query) => $query
                ->whereLike('name', $pattern)
                ->orWhereLike('slug', $pattern))
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'slug', 'environment', 'logo_path'])
            ->map(fn (Project $project): GlobalSearchResultData => new GlobalSearchResultData(
                id: "project:{$project->id}",
                label: $project->name,
                description: $project->environment ?? $project->slug,
                url: route('projects.show', $project->slug, false),
                avatar: ['slug' => $project->slug, 'logoUrl' => $project->logoUrl()],
            ))
            ->all());
    }

    /**
     * Exception groups seen in the last 14 days (the longest range of the Exceptions tab), by
     * class or message, in the projects the user may see; each opens its drawer (#276).
     *
     * @return list<GlobalSearchResultData>
     */
    private function exceptionGroups(User $user, string $pattern): array
    {
        $groups = ExceptionGroup::query()->useWritePdo()
            ->whereIn('project_id', Project::query()->visibleTo($user)->select('id'))
            ->where('last_seen_at', '>=', Date::now()->subDays(14))
            ->where(fn (Builder $query) => $query
                ->whereLike('class', $pattern)
                ->orWhereLike('message', $pattern))
            ->with('project:id,name,slug')
            ->orderByDesc('last_seen_at')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['public_id', 'project_id', 'class', 'message']);
        $results = [];

        foreach ($groups as $group) {
            $project = $group->project;

            if ($project === null) {
                continue;
            }

            $results[] = new GlobalSearchResultData(
                id: "exception:{$group->public_id}",
                label: $group->class,
                description: "{$project->name} · {$group->message}",
                url: route('projects.view', ['project' => $project->slug, 'view' => 'exceptions', 'range' => '14d', 'status' => 'all', 'exception' => $group->public_id], false),
            );
        }

        return $results;
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function projectGroups(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(ProjectGroup::query(), $search, 'name')
            ->where('organisation_id', $user->organisation_id)
            ->whereLike('name', $pattern)
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'description'])
            ->map(fn (ProjectGroup $projectGroup): GlobalSearchResultData => new GlobalSearchResultData(
                id: "project-group:{$projectGroup->id}",
                label: $projectGroup->name,
                description: $projectGroup->description,
                url: route('project-groups.index', ['edit' => $projectGroup->id], false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function users(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(User::query(), $search, 'first_name', 'last_name', 'email')
            ->visibleTo($user)
            ->where(fn (Builder $query) => $query
                ->whereLike('first_name', $pattern)
                ->orWhereLike('last_name', $pattern)
                ->orWhereLike('email', $pattern))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['public_id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $foundUser): GlobalSearchResultData => new GlobalSearchResultData(
                id: "user:{$foundUser->public_id}",
                label: trim("{$foundUser->first_name} {$foundUser->last_name}"),
                description: $foundUser->email,
                url: route('users.index', ['search' => $foundUser->email], false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function userGroups(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(UserGroup::query(), $search, 'name')
            ->where('organisation_id', $user->organisation_id)
            ->whereLike('name', $pattern)
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['public_id', 'name', 'description'])
            ->map(fn (UserGroup $userGroup): GlobalSearchResultData => new GlobalSearchResultData(
                id: "group:{$userGroup->public_id}",
                label: $userGroup->name,
                description: $userGroup->description,
                url: route('groups.index', ['edit' => $userGroup->public_id, 'search' => $userGroup->name], false),
            ))
            ->all());
    }

    /**
     * Open findings (#18) of the projects the user may see, by message or subject (the package,
     * file or setting it is about); each opens its drawer on the Findings tab.
     *
     * The result never repeats the message or subject: they are report text a monitored app
     * sends as it likes, so a custom check could carry a credential in them. It shows only
     * fields Excubia validates: the check id (a short slug, else "finding"), the project's name,
     * the severity, and the fingerprint (64 hex characters) that opens the drawer.
     *
     * @return list<GlobalSearchResultData>
     */
    private function findings(User $user, string $pattern): array
    {
        $findings = Finding::query()->useWritePdo()
            ->whereIn('project_id', Project::query()->visibleTo($user)->select('id'))
            ->where('status', FindingStatusEnum::Open->value)
            ->where(fn (Builder $query) => $this->whereFindingTextIsLike($query, $pattern))
            ->with('project:id,name,slug')
            ->orderByDesc('last_seen_at')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'project_id', 'fingerprint', 'check_id', 'severity']);
        $results = [];

        foreach ($findings as $finding) {
            $project = $finding->project;

            if ($project === null) {
                continue;
            }

            $severity = SeverityEnum::tryFrom($finding->severity);
            $isFingerprintValid = preg_match('/^[0-9a-f]{64}$/', $finding->fingerprint) === 1;
            $results[] = new GlobalSearchResultData(
                id: "finding:{$finding->id}",
                label: preg_match('/^[a-z0-9][a-z0-9._:-]{0,63}$/', $finding->check_id) === 1 ? $finding->check_id : 'finding',
                description: $severity !== null ? "{$project->name} · {$severity->value}" : $project->name,
                url: route('projects.view', ['project' => $project->slug, 'view' => 'findings', ...($isFingerprintValid ? ['finding' => $finding->fingerprint] : [])], false),
            );
        }

        return $results;
    }

    /**
     * Matches a finding's message or subject, ignoring case on every supported database.
     * PostgreSQL (ILIKE) and SQLite (LIKE) already ignore case, but MySQL and MariaDB give a
     * JSON value a binary collation, so their LIKE would be case-sensitive: there both sides
     * are lower-cased.
     *
     * @param  Builder<Finding>  $query
     */
    private function whereFindingTextIsLike(Builder $query, string $pattern): void
    {
        if (! in_array($query->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereLike('finding->message', $pattern)->orWhereLike('finding->subject', $pattern);

            return;
        }

        $lowerPattern = mb_strtolower($pattern);
        $query->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(finding, '$.message'))) LIKE ?", [$lowerPattern])
            ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(finding, '$.subject'))) LIKE ?", [$lowerPattern]);
    }

    /**
     * Roles, for who may list them (Settings → Roles: admins).
     *
     * @return list<GlobalSearchResultData>
     */
    private function roles(User $user, string $search, string $pattern): array
    {
        return array_values($this->relevance(Role::query(), $search, 'name')
            ->where(fn (Builder $roles) => $roles->where('organisation_id', $user->organisation_id)->orWhereNull('organisation_id'))
            ->whereLike('name', $pattern)
            ->orderBy('name')
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name'])
            ->map(fn (Role $role): GlobalSearchResultData => new GlobalSearchResultData(
                id: "role:{$role->id}",
                label: $role->name,
                description: null,
                url: route('roles.edit', $role->id, false),
            ))
            ->all());
    }

    /**
     * Orders a group by how well the query matches, before its own order: a column that starts
     * with the query, then a word in a column that starts with it, then the rest.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  ...$columns  plain column names of the model's table
     * @return Builder<TModel>
     */
    private function relevance(Builder $query, string $search, string ...$columns): Builder
    {
        $lowerSearch = mb_strtolower($search);
        $anyColumnIsLike = '';

        foreach ($columns as $column) {
            $anyColumnIsLike .= ($anyColumnIsLike === '' ? '' : ' OR ')."LOWER({$column}) LIKE ?";
        }

        return $query->orderByRaw(
            "CASE WHEN {$anyColumnIsLike} THEN 0 WHEN {$anyColumnIsLike} THEN 1 ELSE 2 END",
            [...array_fill(0, count($columns), "{$lowerSearch}%"), ...array_fill(0, count($columns), "% {$lowerSearch}%")],
        );
    }
}
