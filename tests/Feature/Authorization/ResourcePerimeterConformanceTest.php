<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteProjectAction;
use App\Actions\ProvisionOrganisationAccessAction;
use App\Actions\RotateProjectTokenAction;
use App\Data\ApiKeyData;
use App\Enums\AlertEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Mail\AlertMail;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\AlertNotification;
use App\Notifications\ResetPasswordNotification;
use App\Services\AlertDispatcherService;
use App\Services\ProjectPerimeterService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\ApiKeys\Testing\CredentialCeilingConformanceService;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    config(['excubia.mcp_enabled' => true]);
});

function perimeterOtherOrganisation(): Organisation
{
    $organisation = (new Organisation)->forceFill(['name' => 'Second organisation']);
    $organisation->save();
    app(ProvisionOrganisationAccessAction::class)->execute($organisation->id);

    return $organisation;
}

function perimeterOtherOrganisationAdmin(): User
{
    $organisation = perimeterOtherOrganisation();
    $teams = app(TeamContextContract::class);
    $teams->switchTo($organisation->id);
    test()->seed(PermissionSeeder::class);
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $teams->switchTo(Organisation::DEFAULT_ID);

    return $admin;
}

/** @param array<string, mixed> $arguments */
function perimeterMcpRequest(string $plainKey, string $toolName = 'list-projects', array $arguments = []): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => $toolName,
            'arguments' => $arguments,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-perimeter-test', 'version' => '1.0.0'],
            ],
        ],
    ], [
        'Authorization' => 'Bearer '.$plainKey,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'tools/call',
        'Mcp-Name' => $toolName,
    ]);
}

it('uses the issuing organisation for MCP keys and refuses a foreign request boundary', function (): void {
    $teams = app(TeamContextContract::class);
    $primaryMember = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $secondaryMember = perimeterOtherOrganisationAdmin();
    $primaryProject = Project::factory()->create(['name' => 'Primary', 'slug' => 'primary-project']);
    $secondaryProject = Project::factory()->create([
        'name' => 'Secondary', 'slug' => 'secondary-project', 'organisation_id' => $secondaryMember->organisation_id,
    ]);
    $scopes = [ApiKeyScopeEnum::ProjectsRead, ApiKeyScopeEnum::ReportsRead, ApiKeyScopeEnum::FindingsRead];
    $primaryKey = app(CreateApiKeyAction::class)->execute($primaryMember, new ApiKeyData('Primary', $scopes, null));
    $secondaryKey = app(CreateApiKeyAction::class)->execute($secondaryMember, new ApiKeyData('Secondary', $scopes, null));

    $secondary = perimeterMcpRequest($secondaryKey)->assertOk();
    expect(array_column(json_decode((string) $secondary->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['projects'], 'slug'))
        ->toBe([$secondaryProject->slug])
        ->and($teams->currentId())->toBe(Organisation::DEFAULT_ID);

    $primary = perimeterMcpRequest($primaryKey)->assertOk();
    expect(array_column(json_decode((string) $primary->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['projects'], 'slug'))
        ->toBe([$primaryProject->slug])
        ->and($teams->currentId())->toBe(Organisation::DEFAULT_ID);

    perimeterMcpRequest($secondaryKey, 'get-latest-report', ['project' => $primaryProject->slug])
        ->assertOk()->assertJsonPath('result.isError', true);
    perimeterMcpRequest($primaryKey, 'get-latest-report', ['project' => $secondaryProject->slug])
        ->assertOk()->assertJsonPath('result.isError', true);

    $teams->switchTo($secondaryMember->organisation_id);
    perimeterMcpRequest($secondaryKey)->assertOk();
    perimeterMcpRequest($primaryKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    expect($teams->currentId())->toBe($secondaryMember->organisation_id);

    $teams->switchTo(Organisation::DEFAULT_ID);
    ApiKey::query()->where('name', 'Primary')->sole()->forceFill(['organisation_id' => $secondaryMember->organisation_id])->saveQuietly();
    perimeterMcpRequest($primaryKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    expect($teams->currentId())->toBe(Organisation::DEFAULT_ID);
});

it('keeps hidden projects unobservable across the production surfaces', function (): void {
    $other = perimeterOtherOrganisation();
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $reader->givePermissionTo(PermissionEnum::CanUseAi->value);
    $visible = Project::factory()->create(['name' => 'Perimeter Front', 'slug' => 'perimeter-front']);
    $hidden = Project::factory()->create(['name' => 'Perimeter Hidden', 'slug' => 'perimeter-hidden', 'visibility' => ProjectVisibilityEnum::Admins]);
    $sibling = Project::factory()->create(['name' => 'Perimeter Front', 'slug' => 'perimeter-front', 'organisation_id' => $other->id]);
    $plainKey = app(CreateApiKeyAction::class)->execute($reader, new ApiKeyData('Perimeter', [ApiKeyScopeEnum::ProjectsRead], null));
    $pushToken = app(RotateProjectTokenAction::class)->execute($visible);
    $reader->pinnedProjects()->attach([$visible->id, $hidden->id, $sibling->id], ['position' => 1]);
    $reader->notifyNow(new AlertNotification(
        ['id' => (string) Str::uuid(), 'event' => 'project.disabled', 'severity' => 'high', 'project' => ['name' => $visible->name, 'slug' => $visible->slug]],
        'Visible alert',
        projectPublicIds: [$visible->public_id],
    ));

    $this->actingAs($reader)->withSession(['auth.password_confirmed_at' => time()]);
    $adapters = [
        'projects.index' => function (): array {
            $projects = $this->getJson(route('projects.index'))->assertOk();

            return ['names' => array_column($projects->json('data'), 'name'), 'total' => $projects->json('meta.total')];
        },
        'projects.show' => fn (): array => ['status' => $this->get(route('projects.show', $hidden->slug))->status()],
        'search' => function (): array {
            $search = $this->getJson(route('search', ['query' => 'Perimeter']))->assertOk()->json('groups');

            return ['names' => array_column(collect($search)->firstWhere('type', 'projects')['items'], 'label')];
        },
        'mcp' => function () use ($plainKey): array {
            $response = perimeterMcpRequest($plainKey)->assertOk();
            $projects = json_decode((string) $response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

            return ['names' => array_column($projects['projects'], 'name')];
        },
        'api.reports.store' => fn (): array => ['status' => $this->postJson(route('api.reports.store'), [], ['Authorization' => 'Bearer '.$pushToken])->status()],
        'profile.export' => function (): array {
            signInForConfirmation($this, auth()->user());
            identityProof($this, 'recent');
            $export = $this->get(route('profile.export'))->assertOk();
            $payload = $export->json();

            return ['projects' => array_column($payload['packages']['excubia']['user_project_pins']['rows'], 'project')];
        },
        'notifications.index' => function (): array {
            $notifications = $this->getJson(route('notifications.index'))->assertOk();
            $unread = $this->getJson(route('notifications.unread-count'))->assertOk();

            return [
                'titles' => array_column(array_column($notifications->json('data'), 'data'), 'body'),
                'total' => $notifications->json('total'),
                'unread' => $unread->json('count'),
            ];
        },
        'excubia:evaluate-schedules' => fn (): array => ['projects' => app(ProjectPerimeterService::class)->scheduledProjects()->orderBy('id')->pluck('public_id')->all()],
    ];

    $conformance = app(PerimeterConformanceService::class);
    $conformance->assertGuardedUserGroupRelation($reader->groups());
    $inventory = ['projects.index', 'projects.show', 'search', 'mcp', 'api.reports.store', 'profile.export', 'notifications.index', 'excubia:evaluate-schedules'];
    $conformance->assertHiddenRowsAreUnobservable($inventory, $adapters, [
        'projects.index' => ['names' => ['Perimeter Front'], 'total' => 1],
        'projects.show' => ['status' => 404],
        'search' => ['names' => ['Perimeter Front']],
        'mcp' => ['names' => ['Perimeter Front']],
        'api.reports.store' => ['status' => 422],
        'profile.export' => ['projects' => ['perimeter-front']],
        'notifications.index' => ['titles' => ['Visible alert'], 'total' => 1, 'unread' => 1],
        'excubia:evaluate-schedules' => ['projects' => [$visible->public_id, $hidden->public_id]],
    ], function () use ($reader, $sibling): void {
        $sibling->update(['name' => 'Perimeter']);
        $reader->notifyNow(new AlertNotification(
            ['id' => (string) Str::uuid(), 'event' => 'project.disabled', 'severity' => 'high', 'project' => ['name' => $sibling->name, 'slug' => $sibling->slug]],
            'Cross-boundary alert',
            projectPublicIds: [$sibling->public_id],
        ));
    });
});

it('passes the package ceiling probe through the live MCP authentication and project evaluator', function (): void {
    $other = perimeterOtherOrganisation();
    $owner = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $project = Project::factory()->create(['name' => 'Owned by this organisation']);
    Project::factory()->create(['name' => 'Owned by the other organisation', 'organisation_id' => $other->id]);
    $plainKey = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Probe', [ApiKeyScopeEnum::ProjectsRead], null));
    $key = ApiKey::query()->sole();
    $otherCeiling = app(PrincipalDirectoryContract::class)->createService('ceiling', $other->id, 'Other ceiling');
    $grantPublicId = DB::table('resource_grants')->where('principal_id', $key->ceiling_principal_id)->value('public_id');
    $team = app(TeamContextContract::class);

    app(CredentialCeilingConformanceService::class)->assertConforms(
        DB::connection(),
        $key->public_id,
        $otherCeiling->id,
        function (?string $requestedBoundary) use ($plainKey, $project, $team): int {
            $previous = $team->currentId();
            $team->switchTo($requestedBoundary);

            try {
                $response = perimeterMcpRequest($plainKey);

                if ($response->isSuccessful()) {
                    $projects = json_decode((string) $response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
                    expect(array_column($projects['projects'], 'name'))->toBe([$project->name]);
                }

                return $response->status();
            } finally {
                $team->switchTo($previous);
            }
        },
        fn () => app(WriteResourceGrantAction::class)->revoke($grantPublicId, $key->organisation_id, 'probe-revoked'),
        fn () => app(PrincipalDirectoryContract::class)->deactivate($owner->principal()->sole(), DeactivationReasonEnum::Offboarded),
    );

    expect($key->fresh()->isActive())->toBeTrue();
});

it('honours live membership windows and rejects cross-organisation role witnesses', function (): void {
    $other = perimeterOtherOrganisation();
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $private = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $group = UserGroup::query()->create(['name' => 'Operators']);
    $siblingGroup = (new UserGroup(['name' => 'Operators']))->forceFill(['organisation_id' => $other->id]);
    $siblingGroup->save();
    $projectGroup = ProjectGroup::query()->create(['name' => 'Operations']);
    $projectGroup->projects()->attach($private);
    syncTestGroupProjectGrants($group, [$projectGroup->id]);

    $adminRole = Role::query()->where('name', RoleEnum::Admin->value)->sole();
    DB::table('model_has_roles')->insert([
        'organisation_id' => $other->id,
        'role_id' => $adminRole->id,
        'model_type' => $reader->getMorphClass(),
        'model_id' => $reader->id,
    ]);

    $startsAt = now()->addHour();
    $expiresAt = $startsAt->addHour();
    app(WriteResourceGroupAction::class)->addMember($group, $reader, $startsAt, $expiresAt, isProvisioning: true);

    expect($private->isVisibleTo($reader))->toBeFalse();
    $this->travelTo($startsAt);
    expect($private->isVisibleTo($reader))->toBeTrue();
    $this->travelTo($expiresAt);
    expect($private->isVisibleTo($reader))->toBeFalse();
});

it('selects the second member boundary for web requests and notification recipients', function (): void {
    $other = perimeterOtherOrganisation();
    $teams = app(TeamContextContract::class);
    $existingProject = Project::factory()->create(['name' => 'First team project', 'slug' => 'same-slug']);
    $otherProject = Project::factory()->create([
        'name' => 'Second team project', 'slug' => $existingProject->slug, 'organisation_id' => $other->id,
    ]);

    $teams->switchTo($other->id);
    $this->seed(PermissionSeeder::class);
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $teams->switchTo(Organisation::DEFAULT_ID);

    $this->actingAs($member)->getJson(route('projects.index'))->assertOk()
        ->assertJsonPath('data.0.name', $otherProject->name)->assertJsonCount(1, 'data');
    expect($teams->currentId())->toBe(Organisation::DEFAULT_ID);

    $perimeter = app(ProjectPerimeterService::class);
    expect($perimeter->asRecipient($member, fn (): bool => $member->can('view', $otherProject)))->toBeTrue()
        ->and($perimeter->asRecipient($member, fn (): bool => $member->can('view', $existingProject)))->toBeFalse()
        ->and($teams->currentId())->toBe(Organisation::DEFAULT_ID);
});

it('requires grant management to expand an assigned project group and retires its grants on deletion', function (): void {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $editor = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $editor->givePermissionTo(PermissionEnum::CanEditProjectGroups->value);
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $private = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $editorGroup = UserGroup::query()->create(['name' => 'Scoped editors']);
    $editorProjects = ProjectGroup::query()->create(['name' => 'Editor projects']);
    $editorProjects->projects()->attach($private);
    syncTestGroupProjectGrants($editorGroup, [$editorProjects->id]);
    mutateTestGroupAssignment($editorGroup->users(), 'attach', $editor->id);

    $readerGroup = UserGroup::query()->create(['name' => 'Scoped readers']);
    $readerProjects = ProjectGroup::query()->create(['name' => 'Reader projects']);
    syncTestGroupProjectGrants($readerGroup, [$readerProjects->id]);
    mutateTestGroupAssignment($readerGroup->users(), 'attach', $reader->id);
    $update = ['name' => $readerProjects->name, 'projects' => [$private->id]];

    $this->actingAs($editor)->put(route('project-groups.update', $readerProjects), $update)->assertForbidden();
    expect($private->isVisibleTo($reader))->toBeFalse();
    $this->actingAs($admin)->put(route('project-groups.update', $readerProjects), $update)->assertRedirect()
        ->assertSessionHasNoErrors();
    expect($private->isVisibleTo($reader))->toBeTrue();

    $this->actingAs($admin)->delete(route('project-groups.destroy', $readerProjects))->assertRedirect();
    expect($private->isVisibleTo($reader))->toBeFalse()
        ->and(DB::table('resource_grants')->where('scope_public_id', $readerProjects->public_id)
            ->whereNotNull('revoked_at')->exists())->toBeTrue();
});

it('uses the installation policy when a super-admin lists an instance group', function (): void {
    $root = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $instanceGroup = (new UserGroup(['name' => 'Protected operators']))->forceFill([
        'organisation_id' => null, 'is_instance' => true,
    ]);
    $instanceGroup->save();

    $this->actingAs($root)->get(route('groups.index'))->assertInertia(fn ($page) => $page
        ->where('groups.data.0.public_id', $instanceGroup->public_id)
        ->where('groups.data.0.can_update', true));
});

it('filters project activity before pagination for an organisation administrator', function (): void {
    $other = perimeterOtherOrganisation();
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $ownProject = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $otherProject = Project::factory()->create(['organisation_id' => $other->id]);
    activity()->performedOn($ownProject)->log('Perimeter activity in own organisation');
    activity()->performedOn($otherProject)->log('Perimeter activity outside organisation');

    $this->actingAs($administrator)->get(route('activity-logs.index', ['search' => 'Perimeter activity']))
        ->assertInertia(fn ($page) => $page->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'Perimeter activity in own organisation'));
});

it('does not list users of another organisation on the admin users page', function (): void {
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherAdmin = perimeterOtherOrganisationAdmin();
    $root = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($otherAdmin)->getJson(route('users.index'))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', $otherAdmin->email);
    $this->get(route('users.index'))->assertOk()->assertInertia(fn ($page) => $page->has('users.data', 1));
    $this->actingAs($root)->getJson(route('users.index'))->assertOk()
        ->assertJsonFragment(['email' => $member->email])->assertJsonFragment(['email' => $otherAdmin->email]);
});

it('does not let an admin of another organisation delete a user', function (): void {
    $victim = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherAdmin = perimeterOtherOrganisationAdmin();

    $this->actingAs($otherAdmin)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('users.destroy', $victim))->assertNotFound();

    expect(User::query()->whereKey($victim->id)->exists())->toBeTrue();
});

it('does not show activity about another organisation users to an admin', function (): void {
    $member = User::factory()->create();
    $otherAdmin = perimeterOtherOrganisationAdmin();
    $group = UserGroup::query()->create(['name' => 'Operations']);
    activity()->performedOn($member)->causedBy($otherAdmin)->log('Perimeter user change in organisation A');
    activity()->performedOn($group)->log('Perimeter group change in organisation A');
    activity('settings')->causedBy($member)->log('Perimeter settings change in organisation A');
    activity('settings')->causedBy($otherAdmin)->log('Perimeter settings change in organisation B');

    $this->actingAs($otherAdmin)->get(route('activity-logs.index', ['search' => 'Perimeter']))->assertOk()
        ->assertInertia(fn ($page) => $page->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'Perimeter settings change in organisation B'));
    $this->get(route('activity-logs.index', ['user_ids' => [$member->public_id]]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('users', 0)->has('activityLogs.data', 0));
});

it('drops admin-only projects from a key once its owner is demoted', function (): void {
    $owner = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $private = Project::factory()->create(['name' => 'Admins only', 'visibility' => ProjectVisibilityEnum::Admins]);
    $plainKey = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Demotion', [ApiKeyScopeEnum::ProjectsRead], null));
    $before = array_column(json_decode((string) perimeterMcpRequest($plainKey)->assertOk()->json('result.content.0.text'), true)['projects'], 'name');
    expect($before)->toContain($private->name);
    syncTestRoles($owner, RoleEnum::Reader->value);
    app(EffectivePermissionResolver::class)->flush();

    $response = perimeterMcpRequest($plainKey);
    $names = $response->isSuccessful()
        ? array_column(json_decode((string) $response->json('result.content.0.text'), true)['projects'] ?? [], 'name')
        : [];

    expect($names)->not->toContain($private->name);
});

it('does not let an admin of another organisation reset a user password', function (): void {
    Notification::fake();
    $victim = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherAdmin = perimeterOtherOrganisationAdmin();

    $this->actingAs($otherAdmin)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('users.password-reset', $victim))->assertNotFound();

    Notification::assertNothingSentTo($victim);
});

it('does not let an admin of another organisation take over an admin account by setting its password', function (): void {
    $victim = assignTestRole(User::factory()->create(['email' => 'admin-a@example.com', 'first_name' => 'Admin', 'timezone' => 'UTC']), RoleEnum::Admin->value);
    $otherAdmin = perimeterOtherOrganisationAdmin();

    $replacementPassword = 'Fixture-Password-9471!';
    $this->actingAs($otherAdmin)->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('users.update', $victim), [
            'first_name' => 'Admin', 'email' => 'admin-a@example.com', 'timezone' => 'UTC',
            'password' => $replacementPassword, 'is_active' => true, 'roles' => [RoleEnum::Reader->value],
        ])->assertNotFound();

    expect(Hash::check($replacementPassword, $victim->fresh()->password))->toBeFalse();
});

it('does not let an admin of another organisation sign a user out everywhere', function (): void {
    $victim = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherAdmin = perimeterOtherOrganisationAdmin();

    $this->actingAs($otherAdmin)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('users.revoke-browser-sessions', $victim))->assertNotFound();
});

it('reserves account-wide changes to shared users for an instance administrator', function (): void {
    Notification::fake();
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $root = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $other = perimeterOtherOrganisation();
    $teams = app(TeamContextContract::class);
    $teams->switchTo($other->id);

    try {
        app(PrincipalDirectoryContract::class)->forMember($member, $other->id, isProvisioning: true);
    } finally {
        $teams->switchTo(Organisation::DEFAULT_ID);
    }

    $this->actingAs($admin)->getJson(route('users.index'))->assertOk()->assertJsonFragment(['email' => $member->email]);
    $this->withSession(['auth.password_confirmed_at' => time()])->post(route('users.password-reset', $member))->assertForbidden();
    Notification::assertNothingSentTo($member);

    $this->actingAs($root)->withSession(['auth.password_confirmed_at' => time()])->post(route('users.password-reset', $member))->assertRedirect();
    Notification::assertSentTo($member, ResetPasswordNotification::class);
});

it('lets the instance administrator update a user with roles from the target team', function (): void {
    $otherAdmin = perimeterOtherOrganisationAdmin();
    $root = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($root)->withSession(['auth.password_confirmed_at' => time()])->put(route('users.update', $otherAdmin), [
        'first_name' => 'Updated', 'email' => $otherAdmin->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Reader->value],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($otherAdmin->fresh()->first_name)->toBe('Updated');
    expect(Role::query()->where('organisation_id', $otherAdmin->organisation_id)->where('name', RoleEnum::Reader->value)
        ->whereIn('id', DB::table('model_has_roles')->where('model_id', $otherAdmin->id)->select('role_id'))->exists())->toBeTrue();
    expect(app(TeamContextContract::class)->currentId())->toBe(Organisation::DEFAULT_ID);
});

it('keeps the deletion of a project in the activity log for a super-admin', function (): void {
    $root = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $project = Project::factory()->create(['name' => 'Perimeter doomed project']);
    $this->actingAs($root)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('projects.destroy', $project), ['confirmation' => $project->name])
        ->assertRedirect();
    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('event', 'deleted')
            ->where('subject_type', $project->getMorphClass())->where('subject_id', (string) $project->id)->exists())->toBeTrue();

    $this->actingAs($root)->get(route('activity-logs.index'))
        ->assertInertia(fn ($page) => $page->where('activityLogs.data', fn ($rows) => collect($rows)
            ->contains(fn ($row) => ($row['event'] ?? null) === 'deleted' && str_contains(json_encode($row), 'Perimeter doomed project'))));
});

it('keeps the history of a deleted private project visible to a grantee and hidden from other auditors', function (): void {
    $grantee = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherAuditor = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $grantee->givePermissionTo(PermissionEnum::CanShowActivityLogs->value);
    $otherAuditor->givePermissionTo(PermissionEnum::CanShowActivityLogs->value);
    $project = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $projectGroup = ProjectGroup::query()->create(['name' => 'Operations']);
    $projectGroup->projects()->attach($project);
    $userGroup = UserGroup::query()->create(['name' => 'On call']);
    mutateTestGroupAssignment($userGroup->users(), 'attach', $grantee->id);
    syncTestGroupProjectGrants($userGroup, [$projectGroup->id]);
    app(RotateProjectTokenAction::class)->execute($project);

    app(DeleteProjectAction::class)->execute($project);

    $projectActivityIds = Activity::query()->where('subject_type', $project->getMorphClass())
        ->where('subject_id', (string) $project->id)->pluck('public_id', 'event');
    expect($projectActivityIds->keys()->all())->toContain('created', 'token_rotated', 'deleted');
    $this->actingAs($grantee)->get(route('activity-logs.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('activityLogs.data', fn ($rows) => $projectActivityIds->diff(collect($rows)->pluck('public_id'))->isEmpty()));
    $this->actingAs($otherAuditor)->get(route('activity-logs.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('activityLogs.data', fn ($rows) => $projectActivityIds->intersect(collect($rows)->pluck('public_id'))->isEmpty()));
});

it('delivers project deletion to authorized subscribers and keeps it visible in the notification centre', function (): void {
    Mail::fake();
    $admin = assignTestRole(User::factory()->create([
        'has_alert_in_app' => true, 'has_alert_emails' => true, 'alert_email_filters' => ['minimum_severity' => 'info'],
    ]), RoleEnum::Admin->value);
    $reader = assignTestRole(User::factory()->create([
        'has_alert_in_app' => true, 'has_alert_emails' => true, 'alert_email_filters' => ['minimum_severity' => 'info'],
    ]), RoleEnum::Reader->value);
    $project = Project::factory()->create(['name' => 'Perimeter deleted project', 'visibility' => ProjectVisibilityEnum::Admins]);
    $control = Project::factory()->create(['name' => 'Perimeter control project']);

    // Control: the same event about a live project reaches the same user in-app.
    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::ProjectDeleted, $control, 'project deleted');
    expect($admin->notifications()->count())->toBe(1);

    app(DeleteProjectAction::class)->execute($project);

    expect($admin->notifications()->count())->toBe(2);
    expect($reader->notifications()->count())->toBe(1);
    Mail::assertSent(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo($admin->email) && $mail->alert['project']['name'] === $project->name);
    Mail::assertNotSent(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo($reader->email) && $mail->alert['project']['name'] === $project->name);
    $this->actingAs($admin)->getJson(route('notifications.index'))->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonFragment(['name' => $project->name]);
    $this->getJson(route('notifications.unread-count'))->assertOk()->assertJsonPath('count', 2);
});
