<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\UpdateUserAction;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\EffectivePermissionResolverService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * What adopting qiick/laravel-access adds to Excubia's authorization (docs/adoption-plan.md §2):
 * an API key never carries the super-admin or permission pass of Gate::before, its owner
 * ceiling counts assigned permissions (every PermissionEnum case for a super-admin), principals follow the package lifecycle, and
 * Excubia's ordinary groups are scoped to the default organisation.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Route::middleware(AuthenticateApiKeyMiddleware::class.':projects:read')
        ->get('/__test/access-gate', fn () => response()->json([
            'can_show_system' => Gate::allows(PermissionEnum::CanShowSystem->value),
            'can_view_projects' => Gate::allows('viewAny', Project::class),
        ]));
});

function accessKeyFor(User $owner): string
{
    return app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Access', [ApiKeyScopeEnum::ProjectsRead], null));
}

it('gives a super-admin web session every permission ability', function () {
    $superAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    expect($superAdmin->can(PermissionEnum::CanShowSystem->value))->toBeTrue();
});

it('limits a key to what its owner is assigned', function () {
    $owner = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $plainKey = accessKeyFor($owner);

    // Admin is assigned can-show-projects but not can-show-system.
    $this->withToken($plainKey)->getJson('/__test/access-gate')
        ->assertOk()
        ->assertJsonPath('can_show_system', false)
        ->assertJsonPath('can_view_projects', true);
});

it('gives the key of a super-admin alone every permission, never the super-admin pass', function () {
    // Decision 2026-11-26: a super-admin's key ceiling is every PermissionEnum case.
    $owner = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $plainKey = accessKeyFor($owner);
    Route::middleware(AuthenticateApiKeyMiddleware::class.':projects:read')
        ->get('/__test/access-undefined', fn () => response()->json(['allowed' => Gate::allows('not-a-permission')]));

    // Policies see the permissions; a Gate ability by name stays closed to keys.
    $this->withToken($plainKey)->getJson('/__test/access-gate')
        ->assertOk()
        ->assertJsonPath('can_show_system', false)
        ->assertJsonPath('can_view_projects', true);
    $this->withToken($plainKey)->getJson('/__test/access-undefined')
        ->assertOk()
        ->assertJsonPath('allowed', false);

    // Demoted: the next request reads the ceiling fresh.
    syncTestRoles($owner, [RoleEnum::Reader->value]);

    $this->withToken($plainKey)->getJson('/__test/access-gate')
        ->assertForbidden()
        ->assertJsonPath('error', 'insufficient_scope');
});

it('reactivates an offboarded member and requires a newly approved credential', function () {
    $owner = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $plainKey = accessKeyFor($owner);
    $update = fn (bool $isActive) => app(UpdateUserAction::class)->execute(
        null, $owner, $owner->first_name, $owner->last_name, $owner->email, $owner->username, null, [RoleEnum::Admin->value], $isActive,
    );

    $update(false);

    expect($owner->principal()->sole()->deactivation_reason)->toBe(DeactivationReasonEnum::Offboarded);
    $this->withToken($plainKey)->getJson('/__test/access-gate')->assertUnauthorized();

    // The list says what the key does: it is revoked, and stays so.
    $key = $owner->apiKeys()->sole();
    expect($key->isRevoked())->toBeTrue()
        ->and(Activity::query()->where('event', ActivityEventEnum::ApiKeyRevoked->value)->count())->toBe(1);

    $update(true);

    expect($owner->principal()->sole()->deactivated_at)->toBeNull();
    $this->withToken($plainKey)->getJson('/__test/access-gate')->assertUnauthorized();
    $this->actingAs($owner->fresh())->get('/settings/api-keys?trashed=all')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('apiKeys.data.0.is_active', false)->whereNot('apiKeys.data.0.revoked_at', null));

    // A key retired before deactivation revoked it is caught by the next save of its owner.
    $key->forceFill(['revoked_at' => null])->saveQuietly();
    $update(true);
    expect($key->fresh()->isRevoked())->toBeTrue();

    $newKey = app(CreateApiKeyAction::class)->execute($owner->fresh(), new ApiKeyData('Reapproved', [ApiKeyScopeEnum::ProjectsRead], null));
    $this->withToken($newKey)->getJson('/__test/access-gate')->assertOk();

    // An ordinary save leaves a live key alone.
    $update(true);
    $this->withToken($newKey)->getJson('/__test/access-gate')->assertOk();
});

it('revokes the connected apps of a deactivated member', function () {
    $owner = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $grant = ApiKey::factory()->create([
        'owner_id' => $owner->id,
        'organisation_id' => $owner->organisation_id,
        'oauth_client_id' => (string) Str::uuid(),
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
    ]);

    app(UpdateUserAction::class)->execute(
        null, $owner, $owner->first_name, $owner->last_name, $owner->email, $owner->username, null, [RoleEnum::Admin->value], false,
    );

    expect($grant->fresh()->revocation_reason)->toBe('sessions_revoked');
});

it('creates an ordinary group in the default organisation', function () {
    $group = UserGroup::query()->create(['name' => 'operators']);

    expect($group->fresh()->is_instance)->toBeFalse()
        ->and($group->fresh()->organisation_id)->toBe(Organisation::DEFAULT_ID)
        ->and($group->fresh()->public_id)->toBeString();
});

it('keeps the API actor limits in a job dispatched behind a key', function () {
    config(['queue.default' => 'database']);
    $owner = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    AccessContext::enter(new ActorContextData(ActorKindEnum::ApiKey, $owner, (string) Str::uuid()));

    try {
        dispatch(function () use ($owner): void {
            Cache::put('access-actor-probe', app(EffectivePermissionResolverService::class)->isSuperAdmin($owner) ? 'super-admin' : 'limited');
        });
    } finally {
        AccessContext::clear();
    }

    $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

    expect(Cache::get('access-actor-probe'))->toBe('limited');
});
