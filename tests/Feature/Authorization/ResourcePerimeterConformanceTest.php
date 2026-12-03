<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\ProvisionOrganisationAccessAction;
use App\Actions\RotateProjectTokenAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\AlertNotification;
use App\Services\ProjectPerimeterService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Groups\WriteResourceGroupAction;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\ApiKeys\Testing\CredentialCeilingConformanceService;

beforeEach(function (): void {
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

function perimeterMcpRequest(string $plainKey): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list-projects',
            'arguments' => [],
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
        'Mcp-Name' => 'list-projects',
    ]);
}

it('keeps hidden projects unobservable across the production surfaces', function (): void {
    $other = perimeterOtherOrganisation();
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $reader->givePermissionTo(PermissionEnum::CanUseAi->value);
    $visible = Project::factory()->create(['name' => 'Perimeter Front', 'slug' => 'perimeter-front']);
    $hidden = Project::factory()->create(['name' => 'Perimeter Hidden', 'slug' => 'perimeter-hidden', 'visibility' => ProjectVisibilityEnum::Admins]);
    $sibling = Project::factory()->create(['name' => 'Perimeter Front', 'slug' => 'perimeter-front', 'organisation_id' => $other->id]);
    $plainKey = app(CreateApiKeyAction::class)->execute($reader, new ApiKeyData('Perimeter', [ApiKeyScopeEnum::McpRead], null));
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
    $plainKey = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Probe', [ApiKeyScopeEnum::McpRead], null));
    $key = ApiKey::query()->sole();
    $otherCeiling = app(PrincipalDirectory::class)->createService('ceiling', $other->id, 'Other ceiling');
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
        fn () => app(PrincipalDirectory::class)->deactivate($owner->principal()->sole(), DeactivationReasonEnum::Offboarded),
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
