<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\RoleEnum;
use App\Http\Requests\Concerns\ValidatesUsernameTrait;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use App\Services\RoleGrantService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\Access\Rules\ExclusiveSuperAdminRoleRule;
use Spatie\Permission\Models\Role;

/**
 * Validates a new dashboard user. The actor may only grant roles they hold (#151).
 *
 * Fleet wire shape is `role_ids` / `group_ids` (Externa). ExclusiveSuperAdminRoleRule still
 * needs role names, so `role_ids` are resolved onto `roles` in prepareForValidation. The
 * legacy `roles` string list stays accepted for API / MCP / older clients.
 */
class StoreUserRequest extends FormRequest
{
    use ValidatesUsernameTrait {
        prepareForValidation as prepareUsernameForValidation;
    }

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', User::class);
    }

    /**
     * Normalize the username (ValidatesUsernameTrait) and resolve `role_ids` onto `roles`
     * names before validation. When both role lists are sent, `role_ids` win so a
     * fleet-shaped client cannot be overridden by a stale names list.
     */
    protected function prepareForValidation(): void
    {
        $this->prepareUsernameForValidation();

        $groupIds = $this->input('group_ids');
        if (is_array($groupIds)) {
            $this->merge(['group_ids' => array_map(
                static fn (mixed $id): mixed => is_string($id) ? strtolower($id) : $id,
                $groupIds,
            )]);
        }

        if (! $this->exists('role_ids')) {
            return;
        }

        $roleIds = array_values(array_filter(array_map(intval(...), (array) $this->input('role_ids', []))));
        $names = Role::query()
            ->whereIn('id', $roleIds)
            ->orderBy('name')
            ->pluck('name')
            ->map(strval(...))
            ->all();

        $this->merge([
            'role_ids' => $roleIds,
            'roles' => $names,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'username' => $this->usernameRules(),
            'timezone' => ['required', 'string', 'timezone:all'],
            'password' => ['required', 'string', $this->passwordRule()],
            'is_active' => ['boolean'],
            ...$this->roleRules(),
            ...$this->groupRules(),
        ];
    }

    /**
     * Password::defaults() checked against the account being saved, never the signed-in admin.
     */
    protected function passwordRule(): Password
    {
        $owner = User::passwordOwner($this->input('first_name'), $this->input('last_name'), $this->input('email'), $this->input('username'));

        return app(PasswordPolicyService::class)->forAccount($owner);
    }

    /**
     * Role names the actor may assign (RoleGrantService: only what they hold); the user and
     * group pages show the same list.
     *
     * @return list<string>
     */
    public static function assignableRolesFor(?User $actor): array
    {
        return $actor === null ? [] : app(RoleGrantService::class)->grantableRoleNames($actor);
    }

    /**
     * The assignable roles with their ids, for the role pickers of the user and group drawers.
     *
     * @return list<array{id: int, name: string, label: string}>
     */
    public static function assignableRoleOptionsFor(?User $actor): array
    {
        return array_values(Role::query()
            ->whereIn('name', self::assignableRolesFor($actor))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Role $role): array => ['id' => (int) $role->id, 'name' => $role->name, 'label' => RoleEnum::labelFor($role->name)])
            ->all());
    }

    /**
     * Public UUIDs for the drawer's group picker.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function assignableGroupOptionsFor(?User $actor): array
    {
        return array_values(self::assignableGroupsFor($actor)
            ->map(fn (UserGroup $group): array => ['id' => $group->public_id, 'name' => $group->name])
            ->all());
    }

    /**
     * Use the same assignment perimeter for the picker, form validation and guarded writes. A
     * write passes the groups it touches (`$onlyIds` or `$onlyPublicIds`), so the policy runs on
     * those instead of the whole group inventory.
     *
     * @param  list<int>|null  $onlyIds
     * @param  list<string>|null  $onlyPublicIds
     * @return Collection<int, UserGroup>
     */
    public static function assignableGroupsFor(?User $actor, ?array $onlyIds = null, ?array $onlyPublicIds = null): Collection
    {
        if ($actor === null || ! Gate::forUser($actor)->allows('viewAny', UserGroup::class)) {
            return new Collection;
        }

        $boundary = $actor->organisation_id;
        $permissions = app(EffectivePermissionResolverService::class);
        $isSuperAdmin = $permissions->isActorSuperAdmin($actor);

        return UserGroup::query()
            ->where(function ($groups) use ($boundary, $isSuperAdmin): void {
                $groups->where('organisation_id', $boundary);

                if ($isSuperAdmin) {
                    $groups->orWhere(fn ($instance) => $instance->whereNull('organisation_id')->where('is_instance', true));
                }
            })
            ->when(! $permissions->isAdmin($actor), fn ($groups) => $groups->whereDoesntHave('projectGroups'))
            ->when($onlyIds !== null, fn ($groups) => $groups->whereIntegerInRaw('id', $onlyIds ?? []))
            ->when($onlyPublicIds !== null, fn ($groups) => $groups->whereIn('public_id', array_map(strtolower(...), $onlyPublicIds ?? [])))
            ->orderBy('name')
            ->get()
            ->filter(fn (UserGroup $group): bool => Gate::forUser($actor)->allows('update', $group));
    }

    /**
     * The validated role names (after role_ids → names mapping).
     *
     * @return list<string>
     */
    public function roles(): array
    {
        return array_values(array_filter($this->array('roles'), is_string(...)));
    }

    /**
     * Resolve the validated UUIDs inside the identity confirmation transaction.
     *
     * @return list<int>
     */
    public function groupIds(): array
    {
        /** @var array<array-key, string> $publicIds */
        $publicIds = $this->validated('group_ids', []);
        if ($publicIds === []) {
            return [];
        }

        $ids = UserGroup::query()->whereIn('public_id', $publicIds)->orderBy('id')->lockForUpdate()->pluck('id');

        if ($ids->count() !== count($publicIds)) {
            throw ValidationException::withMessages(['group_ids' => __('validation.exists', ['attribute' => 'group_ids'])]);
        }

        return array_values($ids->map(intval(...))->all());
    }

    /**
     * Whether the request asked to replace group memberships (create always does when the
     * field is present; update only when `group_ids` is sent).
     */
    public function shouldSyncGroups(): bool
    {
        return $this->exists('group_ids');
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function roleRules(): array
    {
        $assignableNames = self::assignableRolesFor($this->user());
        $assignableIds = array_map(
            static fn (array $role): int => $role['id'],
            self::assignableRoleOptionsFor($this->user() instanceof User ? $this->user() : null),
        );

        return [
            // Fleet wire shape; names are still required for ExclusiveSuperAdminRoleRule.
            'role_ids' => ['sometimes', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'distinct', Rule::in($assignableIds)],
            // Super-admin stands alone; other roles combine (decision 2026-11-26).
            'roles' => ['required', 'array', 'min:1', new ExclusiveSuperAdminRoleRule],
            'roles.*' => ['string', 'distinct', Rule::in($assignableNames)],
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function groupRules(): array
    {
        $assignableIds = self::assignableGroupsFor($this->user() instanceof User ? $this->user() : null, onlyPublicIds: $this->submittedGroupPublicIds())->pluck('public_id')->all();

        return [
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['bail', 'required', 'uuid', 'distinct', Rule::in($assignableIds)],
        ];
    }

    /**
     * The well-formed group UUIDs of the request, the only groups its validation looks up.
     *
     * @return list<string>
     */
    protected function submittedGroupPublicIds(): array
    {
        return array_values(array_filter((array) $this->input('group_ids', []), static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
    }
}
