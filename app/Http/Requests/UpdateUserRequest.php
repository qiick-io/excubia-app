<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use Qiick\Access\Rules\ExclusiveSuperAdminRoleRule;

/**
 * Validates changes to a dashboard user. Users cannot deactivate themselves, and only a
 * super-admin may change their own roles (#151); UpdateUserAction keeps the last active
 * super-admin.
 */
class UpdateUserRequest extends StoreUserRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', $this->target());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($this->target())],
            'username' => $this->usernameRules($this->target()->id),
            'timezone' => ['required', 'string', 'timezone:all'],
            'password' => ['nullable', 'string', Password::default()],
            'is_active' => ['boolean'],
            ...$this->roleRules(),
            ...$this->groupRules(),
            // A super-admin through a group holds no direct role, and needs none to be saved (#474).
            ...(in_array(RoleEnum::SuperAdmin->value, UserGroupRequest::groupRoleNamesOf($this->target()), true)
                ? [
                    'roles' => ['present', 'array', new ExclusiveSuperAdminRoleRule],
                    'role_ids' => ['sometimes', 'array'],
                ]
                : []),
        ];
    }

    /**
     * On update, accept current memberships the actor cannot re-assign so a legacy
     * drawer payload that still lists them validates; SyncUserGroupMembershipsAction
     * only mutates the assignable slice.
     *
     * @return array<string, array<mixed>>
     */
    protected function groupRules(): array
    {
        $actor = $this->user() instanceof User ? $this->user() : null;
        $assignableIds = array_map(
            static fn (array $group): int => $group['id'],
            self::assignableGroupOptionsFor($actor),
        );
        $currentIds = $this->target()->groups()->pluck('user_groups.id')->map(intval(...))->all();
        $acceptedIds = array_values(array_unique([...$assignableIds, ...$currentIds]));

        return [
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['integer', 'distinct', Rule::in($acceptedIds)],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $actor = $this->user();
            $target = $this->target();

            // Direct roles plus the roles of the user's groups: super-admin stands alone (#474).
            if (UserGroupRequest::breaksExclusiveSuperAdmin([...$this->roles(), ...UserGroupRequest::groupRoleNamesOf($target)])) {
                $validator->errors()->add('roles', __('Together with the roles of this user\'s groups, super-admin would be combined with other roles.'));
            }

            // Dropping a membership the actor cannot manage: validation error, never package 500/403.
            // A legacy payload that still lists those ids validates and keeps them via sync.
            if ($this->shouldSyncGroups() && $this->requestsForbiddenGroupRemoval($target, $actor instanceof User ? $actor : null)) {
                $validator->errors()->add('group_ids', __('You cannot remove this user from a group you cannot manage.'));
            }

            if (! $target->is($actor)) {
                return;
            }

            if (! $this->boolean('is_active')) {
                $validator->errors()->add('is_active', __('You cannot deactivate yourself.'));
            }

            if ($this->hasChangedOwnRoles($target) && ! app(EffectivePermissionResolverService::class)->isSuperAdmin($target)) {
                $validator->errors()->add('roles', __('You cannot change your own roles.'));
                $validator->errors()->add('role_ids', __('You cannot change your own roles.'));
            }

            if ($this->shouldSyncGroups() && $this->hasChangedOwnGroups($target, $actor instanceof User ? $actor : null) && ! app(EffectivePermissionResolverService::class)->isSuperAdmin($target)) {
                $validator->errors()->add('group_ids', __('You cannot change your own groups.'));
            }
        }];
    }

    private function hasChangedOwnRoles(User $target): bool
    {
        $current = $target->getRoleNames()->sort()->values()->all();
        $requested = collect($this->roles())->unique()->sort()->values()->all();

        return $current !== $requested;
    }

    /**
     * Compare only the assignable slice so unmanageable memberships do not look like a self-edit.
     */
    private function hasChangedOwnGroups(User $target, ?User $actor): bool
    {
        $assignable = collect(self::assignableGroupOptionsFor($actor))->pluck('id')->map(intval(...));
        $current = $target->groups()->pluck('user_groups.id')->map(intval(...))->intersect($assignable)->sort()->values()->all();
        $requested = collect($this->groupIds())->intersect($assignable)->unique()->sort()->values()->all();

        return $current !== $requested;
    }

    /**
     * True when group_ids omits a current membership outside the actor's assignable set.
     * Listing those ids (legacy drawer) is keep-not-remove; omitting them is a forbidden remove.
     */
    private function requestsForbiddenGroupRemoval(User $target, ?User $actor): bool
    {
        $assignable = collect(self::assignableGroupOptionsFor($actor))->pluck('id')->map(intval(...));
        $unmanageable = $target->groups()->pluck('user_groups.id')->map(intval(...))->diff($assignable);
        $requested = collect($this->groupIds())->map(intval(...));

        return $unmanageable->isNotEmpty() && $unmanageable->diff($requested)->isNotEmpty();
    }

    private function target(): User
    {
        $target = $this->route('user');

        abort_unless($target instanceof User, 404);

        return $target;
    }
}
