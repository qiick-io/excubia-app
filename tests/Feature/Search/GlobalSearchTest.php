<?php

declare(strict_types=1);

use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Models\ExceptionGroup;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\GlobalSearchService;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

/**
 * @return list<string> The labels of one result group in a search answer
 */
function searchLabels(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return array_column($group['items'], 'label');
        }
    }

    return [];
}

it('finds projects by name or slug, linking to the project page', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $project = Project::factory()->create(['name' => 'Billing API', 'slug' => 'billing-api']);
    Project::factory()->create(['name' => 'Marketing site']);

    $answer = $this->actingAs($admin)->getJson(route('search', ['query' => 'bill']))->assertOk()->json();

    expect(searchLabels($answer, 'projects'))->toBe(['Billing API'])
        ->and($answer['groups'][0]['items'][0]['url'])->toBe(route('projects.show', $project->slug, false));

    $answer = $this->actingAs($admin)->getJson(route('search', ['query' => 'billing-a']))->json();

    expect(searchLabels($answer, 'projects'))->toBe(['Billing API']);
});

it('never returns a project the user cannot see', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    Project::factory()->create(['name' => 'Client open']);
    Project::factory()->create(['name' => 'Client hidden', 'visibility' => ProjectVisibilityEnum::Admins]);

    $answer = $this->actingAs($reader)->getJson(route('search', ['query' => 'client']))->assertOk()->json();

    expect(searchLabels($answer, 'projects'))->toBe(['Client open']);
});

it('returns users and groups only to who may list them', function () {
    $admin = assignTestRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.com']), RoleEnum::Admin->value);
    $reader = assignTestRole(User::factory()->create(['first_name' => 'Rita', 'last_name' => 'Reader', 'email' => 'rita@example.com']), RoleEnum::Reader->value);
    // Fixed emails: a random one could contain the query and match another user.
    User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'lovelace@example.com']);
    $userGroup = UserGroup::query()->create(['name' => 'Ada team']);
    ProjectGroup::query()->create(['name' => 'Ada clients']);

    $adminAnswer = $this->actingAs($admin)->getJson(route('search', ['query' => 'ada']))->json();

    expect(searchLabels($adminAnswer, 'users'))->toBe(['Ada Admin', 'Ada Lovelace'])
        ->and(searchLabels($adminAnswer, 'groups'))->toBe(['Ada team'])
        ->and(searchLabels($adminAnswer, 'projectGroups'))->toBe(['Ada clients']);

    $groupResult = collect($adminAnswer['groups'])->firstWhere('type', 'groups')['items'][0];
    expect($groupResult['id'])->toBe('group:'.$userGroup->public_id)
        ->and($groupResult['url'])->toBe(route('groups.index', ['edit' => $userGroup->public_id, 'search' => $userGroup->name], false));

    $readerAnswer = $this->actingAs($reader)->getJson(route('search', ['query' => 'ada']))->json();

    expect(searchLabels($readerAnswer, 'users'))->toBe([])
        ->and(searchLabels($readerAnswer, 'groups'))->toBe([]);
});

it('caps each group', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    Project::factory()->count(GlobalSearchService::LIMIT_PER_GROUP + 2)->sequence(fn ($sequence) => ['name' => "Shop {$sequence->index}"])->create();

    $capped = $this->actingAs($admin)->getJson(route('search', ['query' => 'shop']))->json();

    expect(searchLabels($capped, 'projects'))->toHaveCount(GlobalSearchService::LIMIT_PER_GROUP);
});

it('needs two characters and a signed-in user', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

    $this->actingAs($admin)->getJson(route('search', ['query' => 'a']))->assertUnprocessable();
    auth()->logout();
    $this->getJson(route('search', ['query' => 'billing']))->assertUnauthorized();
});

it('finds recent exception groups of visible projects, linking to their drawer', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $visible = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    $hidden = Project::factory()->create(['slug' => 'hidden', 'visibility' => ProjectVisibilityEnum::Admins]);
    $make = fn (Project $project, string $fingerprint, string $lastSeen) => ExceptionGroup::query()->create([
        'project_id' => $project->id, 'fingerprint' => str_repeat($fingerprint, 64), 'environment' => 'production',
        'class' => 'PaymentException', 'message' => 'Card declined', 'frames' => [], 'previous' => [],
        'context_kind' => 'request', 'context_name' => 'checkout.store', 'count' => 1,
        'first_seen_at' => $lastSeen, 'last_seen_at' => $lastSeen, 'status' => 'open',
    ]);
    $recent = $make($visible, 'a', now()->subDay()->toDateTimeString());
    $make($visible, 'b', now()->subDays(20)->toDateTimeString());
    $make($hidden, 'c', now()->toDateTimeString());

    $answer = $this->actingAs($reader)->getJson(route('search', ['query' => 'payment']))->assertOk()->json();
    $exceptions = collect($answer['groups'])->firstWhere('type', 'exceptions');

    expect($exceptions['items'])->toHaveCount(1)
        ->and($exceptions['items'][0]['url'])->toBe(route('projects.view', ['project' => 'shop', 'view' => 'exceptions', 'range' => '14d', 'status' => 'all', 'exception' => $recent->public_id], false));
});

it('puts a name that starts with the query first, then one with a word that starts with it', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

    foreach (['Asset store', 'Reset tools', 'Big set', 'Settings hub'] as $name) {
        Project::factory()->create(['name' => $name]);
    }

    $answer = $this->actingAs($admin)->getJson(route('search', ['query' => 'SET']))->json();

    expect(searchLabels($answer, 'projects'))->toBe(['Settings hub', 'Big set', 'Asset store', 'Reset tools']);
});

it('never returns a restricted project to another user, only to the member of its group', function () {
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $otherReader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $restricted = Project::factory()->create(['name' => 'Payroll', 'visibility' => ProjectVisibilityEnum::Admins]);
    $projectGroup = ProjectGroup::query()->create(['name' => 'Finance']);
    $projectGroup->projects()->attach($restricted->id);
    $userGroup = UserGroup::query()->create(['name' => 'Finance team']);
    syncTestGroupProjectGrants($userGroup, [$projectGroup->id]);
    mutateTestGroupAssignment($userGroup->users(), 'attach', $member->id);

    expect(searchLabels($this->actingAs($member)->getJson(route('search', ['query' => 'payroll']))->json(), 'projects'))->toBe(['Payroll'])
        ->and(searchLabels($this->actingAs($otherReader)->getJson(route('search', ['query' => 'payroll']))->json(), 'projects'))->toBe([]);
});

it('finds open findings of visible projects by message or subject, linking to their drawer', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $visible = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    $hidden = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $make = fn (Project $project, string $subject, string $status) => $project->findings()->create([
        'fingerprint' => hash('sha256', $project->id.$subject), 'check_id' => 'composer-audit', 'severity' => 'high', 'status' => $status,
        'finding' => ['checkId' => 'composer-audit', 'severity' => 'high', 'status' => 'fail', 'subject' => $subject, 'message' => 'Known Vulnerability'],
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $open = $make($visible, 'guzzlehttp/guzzle', 'open');
    $make($visible, 'symfony/http-kernel', 'resolved');
    $make($hidden, 'league/flysystem', 'open');

    // Other case than stored, on purpose: MySQL and MariaDB compare JSON values with a binary
    // collation, so this proves the search ignores case there too (the MySQL CI job).
    foreach (['vulnerab', 'GUZZLE'] as $query) {
        $answer = $this->actingAs($reader)->getJson(route('search', ['query' => $query]))->assertOk()->json();
        $findings = collect($answer['groups'])->firstWhere('type', 'findings');

        expect($findings['items'])->toBe([[
            'id' => "finding:{$open->id}",
            'label' => 'composer-audit',
            'description' => 'Shop · high',
            'url' => route('projects.view', ['project' => 'shop', 'view' => 'findings', 'finding' => $open->fingerprint], false),
            'avatar' => null,
        ]]);
    }
});

it('never repeats report text in a finding result, only validated fields', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $project = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    // A custom check whose message and subject carry a credential, and whose ids are not valid.
    $project->findings()->create([
        'fingerprint' => 'not-a-fingerprint', 'check_id' => 'Custom Check <b>', 'severity' => 'extreme', 'status' => 'open',
        'finding' => ['checkId' => 'Custom Check <b>', 'status' => 'fail', 'subject' => 'token=sk_live_SYNTHETIC123', 'message' => 'Login failed with password SYNTHETIC-SECRET-456', 'advisoryId' => 'SYNTHETIC-ADVISORY'],
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    foreach (['synthetic', 'sk_live'] as $query) {
        $response = $this->actingAs($admin)->getJson(route('search', ['query' => $query]))->assertOk();

        expect($response->json('groups.0.items'))->toBe([[
            'id' => $response->json('groups.0.items.0.id'),
            'label' => 'finding',
            'description' => 'Shop',
            'url' => route('projects.view', ['project' => 'shop', 'view' => 'findings'], false),
            'avatar' => null,
        ]])
            ->and($response->getContent())->not->toContain('SYNTHETIC')
            ->and($response->getContent())->not->toContain('sk_live')
            ->and($response->getContent())->not->toContain('<b>');
    }
});

it('answers only the display fields of every result', function () {
    $superAdmin = assignTestRole(User::factory()->create(['first_name' => 'Zed', 'email' => 'zed@example.com']), RoleEnum::SuperAdmin->value);
    Project::factory()->create(['name' => 'Zed shop']);
    ProjectGroup::query()->create(['name' => 'Zed clients']);
    UserGroup::query()->create(['name' => 'Zed team']);

    $answer = $this->actingAs($superAdmin)->getJson(route('search', ['query' => 'zed']))->assertOk()->json();

    expect(array_column($answer['groups'], 'type'))->toBe(['projects', 'projectGroups', 'users', 'groups']);

    foreach ($answer['groups'] as $group) {
        expect(array_keys($group))->toBe(['type', 'items']);

        foreach ($group['items'] as $item) {
            expect(array_keys($item))->toBe(['id', 'label', 'description', 'url', 'avatar']);
        }
    }
});

it('returns nothing to a user without any permission, and no project groups to a reader', function () {
    $nobody = User::factory()->create();
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    Project::factory()->create(['name' => 'Ada shop']);
    ProjectGroup::query()->create(['name' => 'Ada clients']);

    expect($this->actingAs($nobody)->getJson(route('search', ['query' => 'ada']))->assertOk()->json('groups'))->toBe([])
        ->and(searchLabels($this->actingAs($reader)->getJson(route('search', ['query' => 'ada']))->json(), 'projectGroups'))->toBe([]);
});

it('drops a restricted project and its findings when the group membership expires', function () {
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $restricted = Project::factory()->create(['name' => 'Payroll', 'visibility' => ProjectVisibilityEnum::Admins]);
    $restricted->findings()->create([
        'fingerprint' => hash('sha256', 'payroll'), 'check_id' => 'composer-audit', 'severity' => 'high', 'status' => 'open',
        'finding' => ['checkId' => 'composer-audit', 'status' => 'fail', 'subject' => 'payroll/payslips', 'message' => 'Known vulnerability'],
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $projectGroup = ProjectGroup::query()->create(['name' => 'Finance']);
    $projectGroup->projects()->attach($restricted->id);
    $userGroup = UserGroup::query()->create(['name' => 'Finance team']);
    syncTestGroupProjectGrants($userGroup, [$projectGroup->id]);
    mutateTestGroupAssignment($userGroup->users(), 'attach', $member->id, ['expires_at' => now()->subMinute()]);

    $answer = $this->actingAs($member)->getJson(route('search', ['query' => 'payroll']))->assertOk()->json();

    expect($answer['groups'])->toBe([]);
});

it('returns roles only to who may list them', function () {
    $superAdmin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    // Admins manage users and projects but not roles (RoleEnum::defaultPermissions()).
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

    expect(searchLabels($this->actingAs($superAdmin)->getJson(route('search', ['query' => 'read']))->json(), 'roles'))->toBe(['reader'])
        ->and(searchLabels($this->actingAs($admin)->getJson(route('search', ['query' => 'read']))->json(), 'roles'))->toBe([]);
});

it('throttles the search', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);

    for ($request = 0; $request < 60; $request++) {
        $this->actingAs($admin)->getJson(route('search', ['query' => 'billing']))->assertOk();
    }

    $this->actingAs($admin)->getJson(route('search', ['query' => 'billing']))->assertTooManyRequests();
});
