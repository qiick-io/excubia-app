<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\ActiveUsersContract;

/**
 * Which users count as active for qiick/laravel-access super-admin governance: `is_active`, and
 * never a soft-deleted account (the model scope). The package's SuperAdminGuard locks and counts
 * these when it decides whether a change would leave no active super-admin.
 */
class ActiveUsersService implements ActiveUsersContract
{
    /**
     * @return Builder<Model>
     */
    public function query(): Builder
    {
        // The contract is typed on the base model, and Builder's template is invariant.
        $userModel = $this->userModel();

        // Id order: the package guard locks these rows, and every guarded write locks users in
        // the same order (SuperAdminGuardService::lockUsers()), so two writes never deadlock on them.
        return $userModel->newQuery()->where('is_active', true)->orderBy($userModel->getKeyName());
    }

    /**
     * The active users who hold the super-admin role directly (in any team) or through any group:
     * a superset of the effective super-admins, so a check runs the resolver on these few rows
     * instead of hydrating every active user.
     *
     * @return Builder<User>
     */
    public function superAdminRoleHolders(): Builder
    {
        $superAdminRoleIds = DB::table(config()->string('permission.table_names.roles'))->where('name', RoleEnum::SuperAdmin->value)->select('id');
        $direct = DB::table(config()->string('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn('role_id', $superAdminRoleIds)
            ->select('model_id');
        $throughGroups = DB::table('user_group_user')
            ->join('user_group_role', 'user_group_role.user_group_id', '=', 'user_group_user.user_group_id')
            ->whereIn('user_group_role.role_id', (clone $superAdminRoleIds))
            ->select('user_group_user.user_id');

        return User::query()->where('is_active', true)
            ->where(fn (Builder $users) => $users->whereIn('id', $direct)->orWhereIn('id', $throughGroups))
            ->orderBy('id');
    }

    private function userModel(): Model
    {
        return new User;
    }
}
