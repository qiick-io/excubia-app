<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\RoleEnum;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Rules\ExclusiveSuperAdminRoleRule;

/**
 * Validates a group with its roles, members and project scope, for both create and update (route
 * `group` on update). Only admins change the project scope (#253): it grants access to projects,
 * admin-only ones included, as changing a project's visibility does.
 * The roles a user may grant follow StoreUserRequest::assignableRolesFor() (only what they
 * hold, #151). Unless they are a super-admin, nobody may join or leave a group that carries
 * roles or a project scope, nor change the roles of a group they belong to: both would change
 * their own access.
 */
class UserGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        $group = $this->route('group');

        return $group instanceof UserGroup
            ? (bool) $this->user()?->can('update', $group)
            : (bool) $this->user()?->can('create', UserGroup::class);
    }

    /** Translate picker UUIDs before applying existing membership and organisation checks. */
    protected function prepareForValidation(): void
    {
        $users = $this->input('users');

        if (! is_array($users)) {
            return;
        }

        $publicIds = array_filter($users, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));

        if ($publicIds !== []) {
            $usersByPublicId = User::query()->whereIn('public_id', array_map(strtolower(...), $publicIds))->pluck('id', 'public_id');
            $this->merge(['users' => array_map(
                static fn (mixed $id): mixed => is_string($id) ? ($usersByPublicId[strtolower($id)] ?? $id) : $id,
                $users,
            )]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $group = $this->route('group');
        $actor = $this->user();
        $boundary = $actor instanceof User ? $actor->organisation_id : null;

        return [
            'name' => ['required', 'string', 'max:100', Rule::unique(UserGroup::class)->where('organisation_id', getPermissionsTeamId())
                ->withoutTrashed()->ignore($group instanceof UserGroup ? $group->id : null)],
            'description' => ['nullable', 'string', 'max:1000'],
            // Super-admin stands alone here too (#474, decision 2026-11-26).
            'roles' => ['array', new ExclusiveSuperAdminRoleRule],
            'roles.*' => ['string', 'distinct', Rule::in(StoreUserRequest::assignableRolesFor($actor instanceof User ? $actor : null))],
            'users' => ['array'],
            'users.*' => ['integer', 'distinct', Rule::exists(User::class, 'id')
                ->where(fn (QueryBuilder $users) => $users->whereIn('id', User::query()->inOrganisation($boundary)->select('id')))],
            'project_groups' => ['array'],
            'project_groups.*' => ['integer', 'distinct', Rule::exists(ProjectGroup::class, 'id')->where('organisation_id', $boundary)],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $actor = $this->user();

            if (! $actor instanceof User) {
                return;
            }

            $permissions = app(EffectivePermissionResolverService::class);
            $group = $this->route('group');
            $requestedProjectGroupIds = $this->projectGroupIds();
            $hasCurrentScope = $group instanceof UserGroup && $group->projectGroups()->exists();
            $isSameScope = $requestedProjectGroupIds === null
                || ($group instanceof UserGroup ? self::hasExactProjectGroups($group, $requestedProjectGroupIds) : $requestedProjectGroupIds === []);

            if (! $isSameScope && ! $permissions->isAdmin($actor)) {
                $validator->errors()->add('project_groups', __('Only admins change which projects a group sees.'));
            }

            // Through any mix of direct and group roles, a member who ends up with super-admin
            // holds nothing else (#474). SQL narrows the members to those who can break it.
            $candidateIds = array_flip($this->exclusiveSuperAdminCandidateIds($group instanceof UserGroup ? $group : null));
            $candidates = $candidateIds === [] ? collect() : User::query()->whereKey(array_keys($candidateIds))->get()->keyBy('id');

            foreach ($this->userIds() as $index => $userId) {
                $member = $candidates->get($userId);

                if ($member instanceof User && self::breaksExclusiveSuperAdmin([...self::directRoleNamesOf($member), ...self::groupRoleNamesOf($member, $group instanceof UserGroup ? $group : null), ...$this->roles()])) {
                    $validator->errors()->add("users.{$index}", __('This member would hold the super-admin role together with other roles.'));
                }
            }

            if ($permissions->isActorSuperAdmin($actor)) {
                return;
            }

            $currentRoles = $group instanceof UserGroup ? $group->roles()->orderBy('name')->pluck('name')->all() : [];
            $requestedRoles = collect($this->roles())->unique()->sort()->values()->all();
            $wasMember = $group instanceof UserGroup && $group->users()->whereKey($actor->getKey())->exists();
            $willBeMember = $this->has('users') ? in_array((int) $actor->getKey(), $this->userIds(), true) : $wasMember;

            $grantsAccess = $currentRoles !== [] || $requestedRoles !== [] || $hasCurrentScope || ($requestedProjectGroupIds ?? []) !== [];

            if ($wasMember !== $willBeMember && $grantsAccess) {
                $validator->errors()->add('users', __('You cannot join or leave a group that carries roles or projects.'));
            }

            if (($wasMember || $willBeMember) && $currentRoles !== $requestedRoles) {
                $validator->errors()->add('roles', __('You cannot change the roles of a group you belong to.'));
            }
        }];
    }

    /** @return list<string> */
    private static function directRoleNamesOf(User $member): array
    {
        $teams = app(TeamContextContract::class);
        $previousTeam = $teams->currentId();

        if ($previousTeam === $member->organisation_id) {
            return array_values($member->roles()->pluck('name')->map(strval(...))->all());
        }

        $teams->switchTo($member->organisation_id);

        try {
            return array_values($member->roles()->pluck('name')->map(strval(...))->all());
        } finally {
            $teams->switchTo($previousTeam);
        }
    }

    /**
     * The role names a user holds through their live groups, except `$except` (the group being
     * saved, whose requested roles replace its stored ones).
     *
     * @return list<string>
     */
    public static function groupRoleNamesOf(User $user, ?UserGroup $except = null): array
    {
        return array_values(UserGroup::query()
            ->where(fn ($groups) => $groups->where('organisation_id', $user->organisation_id)
                ->orWhere(fn ($instance) => $instance->whereNull('organisation_id')->where('is_instance', true)))
            // Expired memberships grant nothing, as in EffectivePermissionResolverService.
            ->whereHas('users', fn ($users) => $users->whereKey($user->getKey())
                ->where(fn ($membership) => $membership->whereNull('user_group_user.expires_at')->orWhere('user_group_user.expires_at', '>', now()))
                ->where(fn ($membership) => $membership->whereNull('user_group_user.starts_at')->orWhere('user_group_user.starts_at', '<=', now())))
            ->when($except !== null, fn ($groups) => $groups->whereKeyNot($except?->getKey()))
            ->with('roles')
            ->get()
            ->flatMap(fn (UserGroup $group) => $group->roles->pluck('name'))
            ->map(strval(...))
            ->all());
    }

    /**
     * Whether a set of role names (with repeats) holds super-admin next to any other role.
     *
     * @param  array<mixed>  $roleNames
     */
    public static function breaksExclusiveSuperAdmin(array $roleNames): bool
    {
        $distinct = array_values(array_unique(array_map(strval(...), $roleNames)));

        return in_array(RoleEnum::SuperAdmin->value, $distinct, true) && count($distinct) > 1;
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return array_values(array_filter($this->array('roles'), is_string(...)));
    }

    /**
     * @return list<int>
     */
    public function userIds(): array
    {
        return array_values(array_map(intval(...), array_filter($this->array('users'), is_numeric(...))));
    }

    /**
     * The requested project scope, sorted and distinct; null keeps the group's own (a request
     * without `project_groups`).
     *
     * @return list<int>|null
     */
    public function projectGroupIds(): ?array
    {
        if (! $this->has('project_groups')) {
            return null;
        }

        $ids = array_values(array_unique(array_map(intval(...), array_filter($this->array('project_groups'), is_numeric(...)))));
        sort($ids);

        return $ids;
    }

    /**
     * Whether the group's project scope is exactly these project groups, counted in SQL instead
     * of reading the whole scope.
     *
     * @param  list<int>  $projectGroupIds  distinct
     */
    public static function hasExactProjectGroups(UserGroup $group, array $projectGroupIds): bool
    {
        $scope = $group->projectGroups()->getQuery();

        return (clone $scope)->count() === count($projectGroupIds)
            && ($projectGroupIds === [] || (clone $scope)->whereIntegerInRaw('project_groups.id', $projectGroupIds)->count() === count($projectGroupIds));
    }

    /**
     * The submitted members who could break super-admin exclusivity, a superset the exact check
     * then confirms: with super-admin requested, members holding another role; without it,
     * members holding super-admin. Direct roles in any team and roles of any other group count.
     *
     * @return list<int>
     */
    private function exclusiveSuperAdminCandidateIds(?UserGroup $group): array
    {
        $userIds = $this->userIds();

        if ($userIds === []) {
            return [];
        }

        $requested = array_values(array_unique($this->roles()));
        $isSuperAdminRequested = in_array(RoleEnum::SuperAdmin->value, $requested, true);

        if ($isSuperAdminRequested && count($requested) > 1) {
            // Every member breaks it; ExclusiveSuperAdminRoleRule flags the roles too.
            return array_values(array_map(intval(...), User::query()->whereIntegerInRaw('id', $userIds)->pluck('id')->all()));
        }

        $operator = $isSuperAdminRequested ? '!=' : '=';
        $roles = config()->string('permission.table_names.roles');
        $direct = DB::table(config()->string('permission.table_names.model_has_roles'))
            ->join($roles, "{$roles}.id", '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereIntegerInRaw('model_has_roles.model_id', $userIds)
            ->where("{$roles}.name", $operator, RoleEnum::SuperAdmin->value)
            ->distinct()
            ->pluck('model_has_roles.model_id');
        $throughGroups = DB::table('user_group_user')
            ->join('user_group_role', 'user_group_role.user_group_id', '=', 'user_group_user.user_group_id')
            ->join($roles, "{$roles}.id", '=', 'user_group_role.role_id')
            ->whereIntegerInRaw('user_group_user.user_id', $userIds)
            ->when($group !== null, fn (QueryBuilder $memberships) => $memberships->where('user_group_user.user_group_id', '!=', $group?->getKey()))
            ->where("{$roles}.name", $operator, RoleEnum::SuperAdmin->value)
            ->distinct()
            ->pluck('user_group_user.user_id');

        return array_values(array_unique(array_map(intval(...), [...$direct->all(), ...$throughGroups->all()])));
    }
}
