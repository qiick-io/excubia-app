<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateUserAction;
use App\Actions\DeleteUserAction;
use App\Actions\UpdateUserAction;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Admin pages for dashboard users, behind `can-*-users` (UserPolicy). Create and edit happen
 * in a drawer on the list page.
 */
class UserController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = ['name', 'email', 'is_active', 'created_at', 'updated_at'];

    /**
     * Lists users with search, sort and pagination. A JSON request feeds the user picker of the
     * group drawer (UserPolicy::pick).
     */
    public function index(ListQueryRequest $request, EffectivePermissionResolver $permissions): Response|JsonResponse
    {
        $actor = $request->user();
        $wantsJson = $request->expectsJson();

        Gate::authorize($wantsJson ? 'pick' : 'viewAny', User::class);

        $sort = $request->sortColumn(self::SORTABLE_COLUMNS, 'created_at');
        $direction = $request->sortDirection('desc');

        abort_unless($actor instanceof User, 403);
        $query = $request->applySearch(User::query()->visibleTo($actor)->withExists('identities'), ['first_name', 'last_name', 'email']);

        if (! $wantsJson) {
            $query->with(['roles:id,name', 'groups:id,public_id,name']);
        }

        // "name" sorts by first, then last name.
        if ($sort === 'name') {
            $query->orderBy('first_name', $direction)->orderBy('last_name', $direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        $users = $query
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        if ($wantsJson) {
            return UserResource::collection($users)->response($request);
        }

        // The row policies compare the roles of every listed user (#486).
        $permissions->preload($users->items());

        return Inertia::render('admin/users/index', [
            'users' => UserResource::collection($users),
            'filters' => $request->filters($sort, $direction),
            'roles' => StoreUserRequest::assignableRoleOptionsFor($actor),
            'groups' => StoreUserRequest::assignableGroupOptionsFor($actor),
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    /**
     * The roles the user may grant, as the paginator JSON the registry picker reads
     * (`paginated-multi-select`), filtered by `search`. One page: roles are few.
     */
    public function assignableRoles(ListQueryRequest $request): JsonResponse
    {
        abort_unless(Gate::any(['pick', 'create'], User::class), 403);

        $actor = $request->user();
        $search = mb_strtolower(trim($request->string('search')->toString()));
        $roles = array_values(array_filter(
            StoreUserRequest::assignableRoleOptionsFor($actor instanceof User ? $actor : null),
            fn (array $role): bool => $search === '' || str_contains(mb_strtolower($role['name'].' '.$role['label']), $search),
        ));

        $paginator = new LengthAwarePaginator($roles, count($roles), max(count($roles), 1), 1, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        $payload = $paginator->toArray();

        return response()->json([
            'data' => $payload['data'],
            'links' => $payload['links'],
            'meta' => array_diff_key($payload, array_flip(['data', 'links'])),
        ]);
    }

    public function store(StoreUserRequest $request, CreateUserAction $createUser): RedirectResponse
    {
        $createUser->execute(
            $request->user(),
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->string('email')->toString(),
            $this->submittedUsername($request),
            $request->string('password')->toString(),
            $request->roles(),
            $request->boolean('is_active', true),
            $request->string('timezone')->toString(),
            $request->groupIds(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User created.')]);

        return to_route('users.index');
    }

    public function update(UpdateUserRequest $request, User $user, UpdateUserAction $updateUser): RedirectResponse
    {
        $updateUser->execute(
            $request->user(),
            $user,
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->string('email')->toString(),
            $this->submittedUsername($request),
            $request->filled('password') ? $request->string('password')->toString() : null,
            $request->roles(),
            $request->boolean('is_active'),
            $request->string('timezone')->toString(),
            $request->shouldSyncGroups() ? $request->groupIds() : null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User updated.')]);

        return to_route('users.index');
    }

    public function destroy(Request $request, User $user, DeleteUserAction $deleteUser): RedirectResponse
    {
        Gate::authorize('delete', $user);

        $deleteUser->execute($user, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User deleted.')]);

        return to_route('users.index');
    }

    /**
     * The username after validation has trimmed, lowercased and canonicalized it.
     */
    private function submittedUsername(StoreUserRequest|UpdateUserRequest $request): ?string
    {
        $username = $request->validated('username');

        return is_string($username) ? $username : null;
    }
}
