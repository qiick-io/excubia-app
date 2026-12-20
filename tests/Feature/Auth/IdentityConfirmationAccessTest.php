<?php

declare(strict_types=1);

use App\Actions\SyncUserGroupProjectGrantsAction;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use PragmaRX\Google2FA\Google2FA;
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

it('asks for a proof before a project joins a project group, bound to that group', function () {
    accessAdmin($this);
    $project = Project::factory()->create();
    $group = ProjectGroup::query()->create(['name' => 'Client A']);
    $other = ProjectGroup::query()->create(['name' => 'Client B']);
    $draft = ['name' => 'Client A', 'projects' => [$project->id]];

    $this->put(route('project-groups.update', $group), ['name' => 'Client A renamed', 'projects' => []])->assertRedirect()->assertSessionHasNoErrors();
    $proof = accessProof($this, 'PUT', route('project-groups.update', $group), $draft);
    expect($group->projects()->count())->toBe(0);

    $this->putJson(route('project-groups.update', $other), $draft, $proof)->assertStatus(423);
    expect($other->projects()->count())->toBe(0);
    $this->put(route('project-groups.update', $group), $draft, $proof)->assertRedirect()->assertSessionHasNoErrors();
    expect($group->projects()->pluck('projects.id')->all())->toBe([$project->id]);
});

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

it('no longer accepts a group membership proof after the group reaches more projects', function () {
    accessAdmin($this);
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $group = UserGroup::query()->create(['name' => 'Client team']);
    $projects = ProjectGroup::query()->create(['name' => 'Client A']);
    app(SyncUserGroupProjectGrantsAction::class)->execute($group, [$projects->id], isProvisioning: true);
    $url = route('users.update', $target);
    $draft = [
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $target->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Reader->value], 'group_ids' => [$group->id],
    ];
    $proof = accessProof($this, 'PUT', $url, $draft);

    $projects->projects()->attach(Project::factory()->create()->id);
    $this->putJson($url, $draft, $proof)->assertStatus(423);
    expect($group->users()->count())->toBe(0);
});

it('no longer accepts a group restore proof after a role the group carries grants something else', function () {
    accessAdmin($this);
    $group = UserGroup::query()->create(['name' => 'Operators']);
    $role = Role::findByName(RoleEnum::Admin->value, 'web');
    mutateTestGroupAssignment($group->roles(), 'sync', [$role->id]);
    mutateTestGroupLifecycle($group, 'delete');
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
    $offer = ['user_id' => $user->id, 'expires_at' => now()->addMinutes(5)->getTimestampMs()];

    $this->withSession(['browser_session_termination_offer' => $offer])->post($url)->assertRedirect();
    // The second request still holds the session copy that carried the offer.
    $this->withSession(['browser_session_termination_offer' => $offer])->post($url)->assertForbidden();
    expect($offers->claim(request()))->toBeNull();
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
