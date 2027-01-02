<?php

declare(strict_types=1);

use App\Actions\SyncPermissionsAction;
use App\Actions\SyncUserGroupProjectGrantsAction;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\BrowserSessionTerminationOfferService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\StepUpActionService;
use App\Services\StepUp\StepUpFactorsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\AccessAuthorityLockService;
use Tests\TestCase;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

const ACCESS_PROOF = RequireIdentityConfirmationMiddleware::PROOF;

beforeEach(fn () => $this->seed(PermissionSeeder::class));

function accessAdmin(TestCase $test): User
{
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    signInForConfirmation($test, $admin);

    return $admin;
}

/** @return array<string, string> */
function accessProof(TestCase $test, string $method, string $url, array $draft): array
{
    $context = $test->json($method, $url, $draft)->assertStatus(423)->json('context');

    return [ACCESS_PROOF => identityProof($test, $context)['proof']];
}

it('refuses a user form with errors before asking for a confirmation', function () {
    accessAdmin($this);
    $taken = User::factory()->create();
    $role = Role::query()->where('name', RoleEnum::Reader->value)->sole();
    // As the drawer sends it: role ids, which the form request resolves to names.
    $draft = [
        'first_name' => 'New', 'last_name' => 'Person', 'email' => $taken->email, 'timezone' => 'UTC',
        'password' => 'chestnut-moon-flowers', 'role_ids' => [$role->id], 'is_active' => true,
    ];

    $this->postJson(route('users.store'), $draft)->assertUnprocessable()->assertJsonValidationErrors('email');

    // One confirmation is enough for the corrected draft, and it fits the draft as it was sent.
    $draft['email'] = 'new.person@example.test';
    $proof = accessProof($this, 'POST', route('users.store'), $draft);
    expect(User::query()->where('email', $draft['email'])->exists())->toBeFalse();
    $this->postJson(route('users.store'), $draft, $proof)->assertRedirect();
    expect(User::query()->where('email', $draft['email'])->exists())->toBeTrue();
});

it('asks for a confirmation before it says whether the own current password or new email is right', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);

    $this->putJson(route('user-password.update'), ['current_password' => 'wrong', 'password' => 'chestnut-moon-flowers', 'password_confirmation' => 'chestnut-moon-flowers'])
        ->assertStatus(423);
    $this->patchJson(route('profile.update'), ['email' => User::factory()->create()->email])->assertStatus(423);
});

it('asks for a proof before a project is shown to other people, bound to that project', function () {
    accessAdmin($this);
    $project = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $other = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $draft = ['name' => $project->name, 'is_enabled' => true, 'visibility' => ProjectVisibilityEnum::Everyone->value];

    // Renaming keeps who sees the project and needs no confirmation.
    $this->put(route('projects.update', $project), ['name' => 'Renamed', 'is_enabled' => true])->assertRedirect()->assertSessionHasNoErrors();
    $proof = accessProof($this, 'PUT', route('projects.update', $project), $draft);
    expect($project->fresh()->visibility)->toBe(ProjectVisibilityEnum::Admins);

    $this->putJson(route('projects.update', $other), $draft, $proof)->assertStatus(423);
    expect($other->fresh()->visibility)->toBe(ProjectVisibilityEnum::Admins);
    $this->put(route('projects.update', $project), $draft, $proof)->assertRedirect()->assertSessionHasNoErrors();
    expect($project->fresh()->visibility)->toBe(ProjectVisibilityEnum::Everyone);
});

it('asks for a proof before a project group gains, loses or drops its projects, bound to that group', function () {
    accessAdmin($this);
    $project = Project::factory()->create();
    $group = ProjectGroup::query()->create(['name' => 'Client A']);
    $other = ProjectGroup::query()->create(['name' => 'Client B']);
    $draft = ['name' => 'Client C', 'projects' => [$project->id]];
    $proof = accessProof($this, 'PUT', route('project-groups.update', $group), $draft);
    expect($group->projects()->count())->toBe(0);

    $this->putJson(route('project-groups.update', $other), $draft, $proof)->assertStatus(423);
    expect($other->projects()->count())->toBe(0);
    $this->put(route('project-groups.update', $group), $draft, $proof)->assertRedirect()->assertSessionHasNoErrors();
    expect($group->projects()->pluck('projects.id')->all())->toBe([$project->id]);

    // Taking a project out, or deleting the group with its grants, changes access as well.
    $this->putJson(route('project-groups.update', $group), ['name' => 'Client A', 'projects' => []])->assertStatus(423);
    $delete = accessProof($this, 'DELETE', route('project-groups.destroy', $group), []);
    $this->deleteJson(route('project-groups.destroy', $other), [], $delete)->assertStatus(423);
    expect(ProjectGroup::query()->count())->toBe(2);
    $this->delete(route('project-groups.destroy', $group), [], $delete)->assertRedirect();
    expect(ProjectGroup::query()->whereKey($group->id)->exists())->toBeFalse();
});

it('decides on the stored visibility when a project edit arrives without a proof', function () {
    accessAdmin($this);
    $project = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Everyone]);

    // Another administrator restricts the project after this request loaded it.
    $this->app->resolving(RequireIdentityConfirmationMiddleware::class, function () use ($project): void {
        DB::table('projects')->where('id', $project->id)->update(['visibility' => ProjectVisibilityEnum::Admins->value]);
    });
    $this->putJson(route('projects.update', $project), ['name' => $project->name, 'is_enabled' => true, 'visibility' => ProjectVisibilityEnum::Everyone->value])
        ->assertStatus(423);
    expect($project->fresh()->visibility)->toBe(ProjectVisibilityEnum::Admins);
});

it('no longer accepts a group write proof after a project group it grants reaches more projects', function () {
    accessAdmin($this);
    $group = UserGroup::query()->create(['name' => 'Client team']);
    $projects = ProjectGroup::query()->create(['name' => 'Client A']);
    $url = route('groups.update', $group);
    $draft = ['name' => 'Client team', 'roles' => [], 'users' => [], 'project_groups' => [$projects->id]];
    $proof = accessProof($this, 'PUT', $url, $draft);

    $projects->projects()->attach(Project::factory()->create()->id);
    $this->putJson($url, $draft, $proof)->assertStatus(423);
    expect($group->projectGroups()->count())->toBe(0);
});

it('takes the access mutex before the locks of a proof, as the access writes do', function () {
    accessAdmin($this);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

    // A refused proof never reaches the write, which would take the mutex itself.
    $draft = [
        'first_name' => $target->first_name, 'last_name' => $target->last_name, 'email' => $target->email, 'timezone' => 'UTC',
        'roles' => [RoleEnum::Reader->value], 'is_active' => true,
    ];
    $this->putJson(route('users.update', $target), $draft, [ACCESS_PROOF => str_repeat('a', 64)])->assertStatus(423);

    // The test's own transaction still holds what the request locked: a second connection has to wait.
    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
    $second = DB::connection('second');
    $second->statement(DB::getDriverName() === 'pgsql' ? "set lock_timeout = '1s'" : 'set session innodb_lock_wait_timeout = 1');
    $second->beginTransaction();

    try {
        expect(fn () => AccessAuthorityLockService::acquire($second))->toThrow(QueryException::class);
    } finally {
        $second->rollBack();
        DB::purge('second');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');

it('keeps the last local factor of a break-glass administrator in SSO-only mode', function () {
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true, 'oidc_only' => true, 'oidc_issuer' => 'https://identity.example.test',
        'oidc_client_id' => 'excubia-test', 'oidc_client_secret' => 'fake-client-secret',
    ]);
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $passkey = $admin->passkeys()->create(['name' => 'Only', 'credential_id' => 'only-passkey', 'credential' => []]);

    // A password alone is refused in SSO-only mode: the passkey is the last way in.
    expect(fn () => app(DeletePasskey::class)($admin, $passkey))->toThrow(ValidationException::class)
        ->and($admin->passkeys()->count())->toBe(1);

    // With a confirmed authenticator app the password works, so the passkey may go.
    $admin->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    $factors = app(StepUpFactorsService::class);
    expect($factors->canSignInWithout($admin, $passkey))->toBeTrue()
        ->and($factors->canSignInWithout($admin, isAuthenticatorRemoved: true))->toBeTrue()
        ->and($factors->canSignInWithout($admin, $passkey, isAuthenticatorRemoved: true))->toBeFalse();

    // The person's own disable request is refused once the passkey is gone.
    $passkey->delete();
    request()->setRouteResolver(fn () => Route::getRoutes()->getByName('two-factor.disable'));
    expect(fn () => app(DisableTwoFactorAuthentication::class)($admin))->toThrow(ValidationException::class)
        ->and($admin->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

it('keeps the enrollment allowance at five minutes from the identity verification', function () {
    signInForConfirmation($this, User::factory()->create());
    $context = $this->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    // The proof is used shortly before it expires: the reads it covers end with it.
    $this->travel(298)->seconds();
    $this->postJson(route('two-factor.enable'), [], [ACCESS_PROOF => $proof])->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();
    $this->travel(2)->seconds();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('confirms an enrollment against the live secret, never one replaced while the request waited', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $context = $this->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $this->postJson(route('two-factor.enable'), [], [ACCESS_PROOF => identityProof($this, $context)['proof']])->assertOk();
    $code = (new Google2FA)->getCurrentOtp($this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey'));

    // Another request replaces the pending secret after this one loaded the account.
    $this->app->resolving(RequireIdentityConfirmationMiddleware::class, function () use ($user): void {
        DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP')]);
    });
    $this->postJson(route('two-factor.confirm'), ['code' => $code])->assertStatus(423);
    expect($user->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('refuses malformed IDs when binding a confirmation', function (string $field, mixed $id) {
    expect(fn () => app(StepUpActionService::class)->assignedRoles(Request::create('/', 'PUT', [$field => [$id]])))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey("{$field}.0"));
})->with(['group_ids', 'role_ids', 'project_groups'])
    ->with(['true' => [true], 'decimal string' => ['1.0'], 'nested array' => [[1]], 'null' => [null], 'empty string' => ['']]);

it('reads integer IDs sent as digits like integers', function () {
    $role = Role::query()->where('name', RoleEnum::Reader->value)->firstOrFail();
    $assigned = fn (int|string $id): array => app(StepUpActionService::class)->assignedRoles(Request::create('/', 'PUT', ['role_ids' => [$id]]));

    expect($assigned((string) $role->id))->toBe($assigned($role->id))
        ->and($assigned($role->id)[0])->toHaveCount(1);
});

it('no longer accepts a group membership proof after the group reaches more projects', function () {
    accessAdmin($this);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = UserGroup::query()->create(['name' => 'Client team']);
    $projects = ProjectGroup::query()->create(['name' => 'Client A']);
    app(SyncUserGroupProjectGrantsAction::class)->execute($group, [$projects->id], isProvisioning: true);
    $url = route('users.update', $target);
    $draft = [
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $target->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Reader->value], 'group_ids' => [$group->public_id],
    ];
    $proof = accessProof($this, 'PUT', $url, $draft);

    $project = Project::factory()->create();
    $didChangeScope = false;
    DB::listen(function (QueryExecuted $query) use ($projects, $project, &$didChangeScope): void {
        if (! $didChangeScope && preg_match('/from .access_locks./', $query->sql) === 1) {
            // Simulate the change being committed while the confirmed request waited for the writers' lock.
            $didChangeScope = true;
            $projects->projects()->attach($project->id);
        }
    });

    $this->putJson($url, $draft, $proof)->assertStatus(423);
    expect($didChangeScope)->toBeTrue()
        ->and($group->users()->count())->toBe(0);
});

it('binds a group membership proof to projects beyond the first locked page', function () {
    accessAdmin($this);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = UserGroup::query()->create(['name' => 'Client team']);
    $projects = ProjectGroup::query()->create(['name' => 'Client A']);
    $projects->projects()->attach(Project::factory()->count(1000)->create()->modelKeys());
    app(SyncUserGroupProjectGrantsAction::class)->execute($group, [$projects->id], isProvisioning: true);
    $url = route('users.update', $target);
    $draft = [
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $target->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Reader->value], 'group_ids' => [$group->public_id],
    ];
    $proof = accessProof($this, 'PUT', $url, $draft);

    // The 1001st project sorts on the second page of the locked scan.
    $projects->projects()->attach(Project::factory()->create()->id);

    $this->putJson($url, $draft, $proof)->assertStatus(423);
    expect($group->users()->count())->toBe(0);
});

it('no longer accepts a group restore proof after a role the group carries grants something else', function () {
    accessAdmin($this);
    $group = UserGroup::query()->create(['name' => 'Operators']);
    $role = Role::findByName(RoleEnum::Admin->value, 'web');
    mutateTestGroupAssignment($group->roles(), 'sync', [$role->id]);
    deleteTestGroup($group);
    $url = route('groups.restore', $group->public_id);
    $proof = accessProof($this, 'POST', $url, []);

    $role->revokePermissionTo($role->permissions()->firstOrFail());
    $this->postJson($url, [], $proof)->assertStatus(423);
    expect($group->fresh()->trashed())->toBeTrue();
});

it('lets only one of two overlapping requests use the offer to sign out other browsers', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $offers = app(BrowserSessionTerminationOfferService::class);
    $url = route('security.revoke-other-browser-sessions');
    $this->get(route('profile.edit'))->assertOk();
    $request = request();
    $request->setLaravelSession(session()->driver());
    $offers->offer($request, $user);
    $offer = session('browser_session_termination_offer');

    $this->withSession(['browser_session_termination_offer' => $offer])->post($url)->assertRedirect();
    // A second request still holds the offer: a copy loaded before a sign-in gave the session a new ID.
    session()->migrate();
    $this->withCookie(config()->string('session.cookie'), session()->getId())
        ->withSession(['browser_session_termination_offer' => $offer])->post($url)->assertForbidden();
});

it('reads the browser session with a row lock that a revocation waits for', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $this->get(route('profile.edit'))->assertOk();
    $locking = false;
    DB::listen(function (QueryExecuted $query) use (&$locking): void {
        $locking = $locking || preg_match('/from [`"]?browser_sessions[`"]? .*for update/i', $query->sql) === 1;
    });

    $request = Request::create('/');
    $request->setLaravelSession(session()->driver());
    expect(app(StepUpActionService::class)->hasUsableBrowser($request, $user))->toBeTrue()->and($locking)->toBeTrue();
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');

it('publishes the enrollment and Security allowances only once the confirmed change is committed', function () {
    signInForConfirmation($this, User::factory()->create());
    $security = route('security.edit');
    $context = $this->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [ACCESS_PROOF => identityProof($this, $context)['proof']];
    $allowances = ['identity_confirmation.totp_enrollment', RequireRecentIdentityMiddleware::SECURITY_CONTINUATION];

    // The test runs inside one transaction: level 1 is where the request's own transaction has ended.
    $publishedBeforeCommit = null;
    Event::listen(TransactionCommitted::class, function () use ($allowances, &$publishedBeforeCommit): void {
        if (DB::transactionLevel() === 1) {
            $publishedBeforeCommit = session()->hasAny($allowances);
        }
    });
    $this->from($security)->post(route('two-factor.enable'), [], $proof)->assertRedirect($security);

    expect($publishedBeforeCommit)->toBeFalse()->and(session()->has($allowances))->toBeTrue();
});

it('locks every built-in role at once and by ID before the permission sync writes', function () {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    app(SyncPermissionsAction::class)->execute();

    $writes = array_keys(array_filter($queries, fn (string $sql): bool => preg_match('/^(insert into|delete from|update) .role/', $sql) === 1));
    $lock = array_key_first(array_filter($queries, fn (string $sql): bool => preg_match('/from .roles. where .* in \(\?, \?, \?\) order by .id. asc/', $sql) === 1));
    $mutex = array_key_first(array_filter($queries, fn (string $sql): bool => preg_match('/from .access_locks./', $sql) === 1));
    // The access mutex first, as a confirmed browser write takes it, then the roles, then the writes.
    expect($lock)->not->toBeNull()->and($mutex)->not->toBeNull()->and($mutex)->toBeLessThan($lock)->and($lock)->toBeLessThan(min($writes));
});

it('binds the enrollment allowance to the secret its own enable stored, not to a later replacement', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $context = $this->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [ACCESS_PROOF => identityProof($this, $context)['proof']];

    // Another browser's enable replaces the pending secret right after this one commits.
    $replacement = Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP');
    Event::listen(TransactionCommitted::class, function () use ($user, $replacement): void {
        if (DB::transactionLevel() === 1) {
            DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => $replacement]);
        }
    });
    $this->postJson(route('two-factor.enable'), [], $proof)->assertOk();

    // The next request loads the account as it is stored now.
    $user->refresh();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('no longer accepts a group update proof that keeps the group scope after that scope reaches more projects', function () {
    accessAdmin($this);
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = UserGroup::query()->create(['name' => 'Client team']);
    $projects = ProjectGroup::query()->create(['name' => 'Client A']);
    app(SyncUserGroupProjectGrantsAction::class)->execute($group, [$projects->id], isProvisioning: true);
    $url = route('groups.update', $group);
    // Without `project_groups` the write keeps the grants the group has.
    $draft = ['name' => 'Client team', 'roles' => [], 'users' => [$member->id]];
    $proof = accessProof($this, 'PUT', $url, $draft);

    $projects->projects()->attach(Project::factory()->create()->id);
    $this->putJson($url, $draft, $proof)->assertStatus(423);
    expect($group->users()->count())->toBe(0);
});
