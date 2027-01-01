<?php

declare(strict_types=1);

use App\Actions\SyncFindingLifecycleAction;
use App\Actions\UpdateFindingDismissalAction;
use App\Data\FindingDismissalData;
use App\Enums\FindingDismissalKindEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Models\Finding;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Fleet pages (#19, #20, #23): upgrade readiness, advisory exposure and the end-of-life calendar
 * across the projects the user may see: blockers and package risks from the open findings of the
 * lifecycle (#148), dismissed ones apart, the rest from the latest report of each.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2026-11-07 12:00:00');
});

/**
 * A finding of one core check as the report schema sends it.
 *
 * @param  array<string, mixed>  $details
 * @return array<string, mixed>
 */
function fleetFinding(string $checkId, string $status, string $severity, string $subject, array $details = [], ?string $advisoryId = null): array
{
    return array_filter([
        'checkId' => $checkId,
        'severity' => $severity,
        'status' => $status,
        'subject' => $subject,
        'message' => 'Finding of '.$subject,
        'fixHint' => '',
        'evidenceUrl' => $advisoryId === null ? null : 'https://packagist.org/security-advisories/'.$advisoryId,
        'advisoryId' => $advisoryId,
        'details' => $details === [] ? null : $details,
    ], fn (mixed $value): bool => $value !== null);
}

/**
 * Stores a report for the project with the given checks (id => findings) and runtimes, and moves
 * the finding lifecycle with it, as a push does.
 *
 * @param  array<string, list<array<string, mixed>>>  $checks
 * @param  array<string, mixed>  $runtimes
 */
function fleetReport(Project $project, array $checks, array $runtimes = [], string $receivedAt = '2026-11-07 08:00:00', int $planSteps = 0): void
{
    $statusOf = function (array $findings): string {
        $statuses = array_column($findings, 'status');

        return in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'pass');
    };

    $report = $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => $receivedAt,
        'generated_at' => $receivedAt,
        'report' => [
            'schemaVersion' => 1,
            'project' => ['php' => null, 'laravel' => null, 'node' => null, ...$runtimes],
            'checks' => array_map(fn (string $checkId): array => [
                'checkId' => $checkId,
                'name' => $checkId,
                'status' => $statusOf($checks[$checkId]),
                'findings' => $checks[$checkId],
            ], array_keys($checks)),
            'upgradePlan' => $planSteps === 0 ? [] : array_map(fn (int $step): array => ['stepNumber' => $step, 'message' => 'Step '.$step], range(1, $planSteps)),
        ],
    ]);
    app(SyncFindingLifecycleAction::class)->execute($project, $report);
}

/**
 * Dismisses the project's open finding of the subject, as a user does on the Findings tab.
 */
function fleetDismiss(Project $project, string $subject, string $reason, ?string $until = null): void
{
    $finding = Finding::query()->whereBelongsTo($project)->get()->firstWhere(fn (Finding $finding): bool => $finding->finding['subject'] === $subject);
    app(UpdateFindingDismissalAction::class)->execute($finding, fleetAdmin(), new FindingDismissalData(
        FindingDismissalKindEnum::AcceptedRisk,
        $reason,
        $until === null ? null : Date::parse($until),
    ));
}

/**
 * @return array{version: string, cycle: string|null, securitySupportEndsOn: string|null, activeSupportEndsOn: string|null}
 */
function fleetRuntime(string $version, ?string $cycle, ?string $securityEndsOn, ?string $activeEndsOn = null): array
{
    return ['version' => $version, 'cycle' => $cycle, 'securitySupportEndsOn' => $securityEndsOn, 'activeSupportEndsOn' => $activeEndsOn];
}

function fleetReader(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
}

function fleetAdmin(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
}

it('shows how many projects can move to the next Laravel major and what blocks the others', function () {
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    fleetReport($shop, ['laravel-next-blocker' => [
        fleetFinding('laravel-next-blocker', 'fail', 'medium', 'spatie/laravel-ray', ['package' => 'spatie/laravel-ray', 'lockedVersion' => '1.40.0', 'targetMajor' => 14]),
        fleetFinding('laravel-next-blocker', 'warn', 'low', 'livewire/livewire', ['package' => 'livewire/livewire', 'lockedVersion' => '3.5.0', 'targetMajor' => 14]),
    ]], ['laravel' => fleetRuntime('v13.1.0', '13', '2028-03-17')], planSteps: 2);
    $blog = Project::factory()->create(['name' => 'Blog', 'slug' => 'blog']);
    // Private packages are counted, not checked: the project is still ready.
    fleetReport($blog, ['laravel-next-blocker' => [
        fleetFinding('laravel-next-blocker', 'skipped', 'info', 'private packages', ['count' => 2]),
    ]], ['laravel' => fleetRuntime('13.4.0', '13', '2028-03-17')]);
    $legacy = Project::factory()->create(['name' => 'Legacy', 'slug' => 'legacy']);
    fleetReport($legacy, ['laravel-next-blocker' => []], ['laravel' => fleetRuntime('12.0.0', '12', '2027-02-24')]);
    // Laravel not locked: the check skipped without a count.
    $tool = Project::factory()->create(['name' => 'Tool', 'slug' => 'tool']);
    fleetReport($tool, ['laravel-next-blocker' => [fleetFinding('laravel-next-blocker', 'skipped', 'info', 'laravel/framework')]]);
    Project::factory()->create(['name' => 'New', 'slug' => 'new']);

    $this->actingAs(fleetReader())->get(route('fleet.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('fleet/index')
            ->where('view', 'readiness')
            ->where('advisories', null)
            ->where('calendar', null)
            ->where('readiness.targets', [
                ['targetMajor' => 13, 'ready' => 1, 'total' => 1],
                ['targetMajor' => 14, 'ready' => 1, 'total' => 2],
            ])
            ->where('readiness.unknown', 2)
            ->where('readiness.projects.0.project', ['slug' => 'shop', 'name' => 'Shop'])
            ->where('readiness.projects.0.status', 'blocked')
            ->where('readiness.projects.0.targetMajor', 14)
            ->where('readiness.projects.0.laravelVersion', '13.1.0')
            ->where('readiness.projects.0.planSteps', 2)
            ->where('readiness.projects.0.blockers', [
                ['package' => 'spatie/laravel-ray', 'lockedVersion' => '1.40.0', 'isPreReleaseOnly' => false],
                ['package' => 'livewire/livewire', 'lockedVersion' => '3.5.0', 'isPreReleaseOnly' => true],
            ])
            ->where('readiness.projects.1.project.slug', 'blog')
            ->where('readiness.projects.1.status', 'ready')
            ->where('readiness.projects.1.uncheckedPackages', 2)
            ->where('readiness.projects.2.project.slug', 'legacy')
            ->where('readiness.projects.2.status', 'ready')
            ->where('readiness.projects.2.targetMajor', 13)
            ->where('readiness.projects.3.project.slug', 'new')
            ->where('readiness.projects.3.status', 'unknown')
            ->where('readiness.projects.3.hasReport', false)
            ->where('readiness.projects.4.project.slug', 'tool')
            ->where('readiness.projects.4.status', 'unknown'));
});

it('lists the projects exposed to each advisory or package with locked and fixed versions', function () {
    $guzzle = ['package' => 'guzzlehttp/guzzle', 'affectedVersions' => '>=7.0.0,<7.4.5', 'fixedVersions' => ['7.4.5']];
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    fleetReport($shop, [
        'composer-advisories' => [fleetFinding('composer-advisories', 'fail', 'critical', 'guzzlehttp/guzzle', [...$guzzle, 'lockedVersion' => '7.4.0'], 'PKSA-1234')],
        'npm-advisories' => [
            fleetFinding('npm-advisories', 'warn', 'medium', 'axios', ['package' => 'axios', 'lockedVersion' => '1.6.0', 'fixedVersions' => []], 'GHSA-wf5p-g6vw-rhxx'),
            fleetFinding('npm-advisories', 'skipped', 'info', 'private packages', ['count' => 1]),
        ],
        'composer-abandoned' => [fleetFinding('composer-abandoned', 'warn', 'high', 'swiftmailer/swiftmailer', ['package' => 'swiftmailer/swiftmailer', 'lockedVersion' => '6.3.0', 'replacement' => 'symfony/mailer'])],
    ]);
    $blog = Project::factory()->create(['name' => 'Blog', 'slug' => 'blog']);
    // A finding of an older report of Blog that the latest one resolved does not count.
    fleetReport($blog, ['composer-stale' => [fleetFinding('composer-stale', 'warn', 'low', 'jenssegers/agent', ['package' => 'jenssegers/agent', 'lockedVersion' => '2.6.4'])]], receivedAt: '2026-11-01 08:00:00');
    fleetReport($blog, ['composer-stale' => [], 'composer-advisories' => [fleetFinding('composer-advisories', 'fail', 'high', 'guzzlehttp/guzzle', [...$guzzle, 'lockedVersion' => 'v7.2.0'], 'PKSA-1234')]]);

    $this->actingAs(fleetReader())->get(route('fleet.view', ['view' => 'advisories']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('fleet/index')
            ->where('view', 'advisories')
            ->where('readiness', null)
            ->has('advisories', 3)
            ->where('advisories.0', [
                'key' => 'composer-advisories|guzzlehttp/guzzle|PKSA-1234',
                'kind' => 'advisory',
                'ecosystem' => 'composer',
                'package' => 'guzzlehttp/guzzle',
                'advisoryId' => 'PKSA-1234',
                'evidenceUrl' => 'https://packagist.org/security-advisories/PKSA-1234',
                'replacement' => null,
                'severity' => 'critical',
                'projects' => [
                    ['slug' => 'blog', 'name' => 'Blog', 'lockedVersion' => '7.2.0', 'fixedVersions' => ['7.4.5'], 'severity' => 'high'],
                    ['slug' => 'shop', 'name' => 'Shop', 'lockedVersion' => '7.4.0', 'fixedVersions' => ['7.4.5'], 'severity' => 'critical'],
                ],
            ])
            ->where('advisories.1.kind', 'abandoned')
            ->where('advisories.1.replacement', 'symfony/mailer')
            ->where('advisories.2.ecosystem', 'npm')
            ->where('advisories.2.advisoryId', 'GHSA-wf5p-g6vw-rhxx')
            ->where('dismissedAdvisories', []));
    $this->get(route('fleet.view', ['view' => 'advisories', 'search' => 'PKSA']))
        ->assertInertia(fn (Assert $page) => $page->where('search', 'PKSA')
            ->has('advisories', 1)->where('advisories.0.advisoryId', 'PKSA-1234')
            ->where('advisoryCoverage.total', 2));

});

it('keeps a dismissed blocker from blocking and lists it apart with its dismissal', function () {
    $blocker = fn (string $package, string $status): array => fleetFinding('laravel-next-blocker', $status, 'medium', $package, ['package' => $package, 'lockedVersion' => '1.0.0', 'targetMajor' => 14]);
    $laravel = ['laravel' => fleetRuntime('13.1.0', '13', '2028-03-17')];
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    fleetReport($shop, ['laravel-next-blocker' => [$blocker('spatie/laravel-ray', 'fail')]], $laravel);
    fleetDismiss($shop, 'spatie/laravel-ray', 'Dev only, removed before the upgrade', '2026-12-31');
    $blog = Project::factory()->create(['name' => 'Blog', 'slug' => 'blog']);
    fleetReport($blog, ['laravel-next-blocker' => [$blocker('livewire/livewire', 'fail'), $blocker('filament/filament', 'fail')]], $laravel);
    fleetDismiss($blog, 'filament/filament', 'Upgrading with the next release');
    // An expired dismissal holds no more: the blocker blocks again.
    $legacy = Project::factory()->create(['name' => 'Legacy', 'slug' => 'legacy']);
    fleetReport($legacy, ['laravel-next-blocker' => [$blocker('laravel/ui', 'fail')]], $laravel);
    fleetDismiss($legacy, 'laravel/ui', 'Expired', '2026-11-06');

    $this->actingAs(fleetReader())->get(route('fleet.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('readiness.targets', [['targetMajor' => 14, 'ready' => 1, 'total' => 3]])
            ->where('readiness.projects.0.project.slug', 'blog')
            ->where('readiness.projects.0.status', 'blocked')
            ->where('readiness.projects.0.blockers', [['package' => 'livewire/livewire', 'lockedVersion' => '1.0.0', 'isPreReleaseOnly' => false]])
            ->where('readiness.projects.0.dismissedBlockers', [[
                'package' => 'filament/filament',
                'lockedVersion' => '1.0.0',
                'isPreReleaseOnly' => false,
                'dismissal' => ['reason' => 'Upgrading with the next release', 'until' => null],
            ]])
            ->where('readiness.projects.1.project.slug', 'legacy')
            ->where('readiness.projects.1.status', 'blocked')
            ->where('readiness.projects.1.dismissedBlockers', [])
            ->where('readiness.projects.2.project.slug', 'shop')
            ->where('readiness.projects.2.status', 'ready')
            ->where('readiness.projects.2.blockers', [])
            ->where('readiness.projects.2.dismissedBlockers.0.package', 'spatie/laravel-ray')
            ->where('readiness.projects.2.dismissedBlockers.0.dismissal', ['reason' => 'Dev only, removed before the upgrade', 'until' => '2026-12-31']));
});

it('leaves dismissed findings out of the advisory exposure and lists them apart', function () {
    $guzzle = fn (string $locked): array => fleetFinding('composer-advisories', 'fail', 'critical', 'guzzlehttp/guzzle', ['package' => 'guzzlehttp/guzzle', 'lockedVersion' => $locked, 'fixedVersions' => ['7.4.5']], 'PKSA-1234');
    $abandoned = fleetFinding('composer-abandoned', 'warn', 'high', 'swiftmailer/swiftmailer', ['package' => 'swiftmailer/swiftmailer', 'lockedVersion' => '6.3.0', 'replacement' => 'symfony/mailer']);
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    fleetReport($shop, ['composer-advisories' => [$guzzle('7.4.0')], 'composer-abandoned' => [$abandoned]]);
    fleetDismiss($shop, 'guzzlehttp/guzzle', 'Not reachable: no user input reaches the client', '2027-01-31');
    fleetDismiss($shop, 'swiftmailer/swiftmailer', 'Replaced next sprint');
    $blog = Project::factory()->create(['name' => 'Blog', 'slug' => 'blog']);
    fleetReport($blog, ['composer-advisories' => [$guzzle('7.2.0')]]);

    $this->actingAs(fleetReader())->get(route('fleet.view', 'advisories'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('advisories', 1)
            ->where('advisories.0.key', 'composer-advisories|guzzlehttp/guzzle|PKSA-1234')
            ->where('advisories.0.projects', [['slug' => 'blog', 'name' => 'Blog', 'lockedVersion' => '7.2.0', 'fixedVersions' => ['7.4.5'], 'severity' => 'critical']])
            ->has('dismissedAdvisories', 2)
            ->where('dismissedAdvisories.0', [
                'key' => 'shop|'.Finding::query()->whereBelongsTo($shop)->where('check_id', 'composer-advisories')->value('fingerprint'),
                'project' => ['slug' => 'shop', 'name' => 'Shop'],
                'kind' => 'advisory',
                'ecosystem' => 'composer',
                'package' => 'guzzlehttp/guzzle',
                'advisoryId' => 'PKSA-1234',
                'lockedVersion' => '7.4.0',
                'severity' => 'critical',
                'dismissal' => ['reason' => 'Not reachable: no user input reaches the client', 'until' => '2027-01-31'],
            ])
            ->where('dismissedAdvisories.1.package', 'swiftmailer/swiftmailer')
            ->where('dismissedAdvisories.1.dismissal', ['reason' => 'Replaced next sprint', 'until' => null]));

    // A resolved finding leaves both lists, dismissed or not.
    fleetReport($shop, ['composer-advisories' => [], 'composer-abandoned' => [$abandoned]]);

    $this->actingAs(fleetReader())->get(route('fleet.view', 'advisories'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('advisories', 1)
            ->has('dismissedAdvisories', 1)
            ->where('dismissedAdvisories.0.package', 'swiftmailer/swiftmailer'));
});

it('shows PHP, Laravel and Node support windows in deadline order across projects', function () {
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    fleetReport($shop, [], [
        'php' => fleetRuntime('8.4.3', '8.4', '2028-12-31', '2026-12-31'),
        'laravel' => fleetRuntime('v13.1.0', '13', '2028-03-17', '2027-09-17'),
    ]);
    $legacy = Project::factory()->create(['name' => 'Legacy', 'slug' => 'legacy']);
    fleetReport($legacy, [], [
        'php' => fleetRuntime('8.1.0', '8.1', '2025-12-31', '2023-11-25'),
        'node' => fleetRuntime('22', '22', '2027-04-30'),
    ]);
    // No cycle matched: no dates, so no row.
    $tool = Project::factory()->create(['name' => 'Tool', 'slug' => 'tool']);
    fleetReport($tool, [], ['php' => fleetRuntime('8.5.0', null, null)]);

    $this->actingAs(fleetReader())->get(route('fleet.view', 'eol'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('fleet/index')
            ->where('view', 'eol')
            ->where('calendar.filters.sort', 'deadline')
            ->where('calendar.filters.direction', 'asc')
            ->where('calendar.hasRows', true)
            ->has('calendar.rows.data', 4)
            ->where('calendar.rows.data.0', [
                'project' => ['slug' => 'legacy', 'name' => 'Legacy', 'logoUrl' => null, 'groups' => []],
                'name' => 'php',
                ...fleetRuntime('8.1.0', '8.1', '2025-12-31', '2023-11-25'),
                'deadline' => '2025-12-31',
                'status' => 'ended',
            ])
            ->where('calendar.rows.data.1.name', 'node')
            ->where('calendar.rows.data.1.status', 'ending')
            ->where('calendar.rows.data.2.name', 'laravel')
            ->where('calendar.rows.data.2.version', '13.1.0')
            ->where('calendar.rows.data.2.status', 'supported')
            ->where('calendar.rows.data.3.deadline', '2028-12-31'));

    $this->get(route('fleet.view', ['view' => 'eol', 'direction' => 'desc']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('calendar.rows.data.0.deadline', '2028-12-31')
            ->where('calendar.rows.data.3.deadline', '2025-12-31'));
});

it('keeps every project runtime together for each calendar sort', function () {
    $alpha = Project::factory()->create(['name' => 'Alpha', 'slug' => 'alpha']);
    fleetReport($alpha, [], [
        'php' => fleetRuntime('8.3.1', '8.3', '2026-12-01'),
        'laravel' => fleetRuntime('13.0.1', '13', '2026-12-10'),
        'node' => fleetRuntime('22.1.0', '22', '2026-12-20'),
    ]);
    $beta = Project::factory()->create(['name' => 'Beta', 'slug' => 'beta']);
    fleetReport($beta, [], [
        'php' => fleetRuntime('8.3.2', '8.3', '2026-12-02'),
        'laravel' => fleetRuntime('13.0.2', '13', '2026-12-03'),
        'node' => fleetRuntime('22.2.0', '22', '2026-12-04'),
    ]);

    $sorts = [
        ['deadline', 'asc', ['alpha', 'alpha', 'alpha', 'beta', 'beta', 'beta'], ['php', 'laravel', 'node', 'php', 'laravel', 'node']],
        ['deadline', 'desc', ['alpha', 'alpha', 'alpha', 'beta', 'beta', 'beta'], ['node', 'laravel', 'php', 'node', 'laravel', 'php']],
        ['name', 'asc', ['alpha', 'alpha', 'alpha', 'beta', 'beta', 'beta'], ['laravel', 'node', 'php', 'laravel', 'node', 'php']],
        ['name', 'desc', ['beta', 'beta', 'beta', 'alpha', 'alpha', 'alpha'], ['php', 'node', 'laravel', 'php', 'node', 'laravel']],
    ];

    $this->actingAs(fleetReader());

    foreach ($sorts as [$sort, $direction, $expectedProjects, $expectedRuntimes]) {
        $this->get(route('fleet.view', [
            'view' => 'eol',
            'sort' => $sort,
            'direction' => $direction,
        ]))->assertInertia(function (Assert $page) use ($expectedProjects, $expectedRuntimes): void {
            $rows = $page->toArray()['props']['calendar']['rows']['data'];

            expect(array_column(array_column($rows, 'project'), 'slug'))->toBe($expectedProjects)
                ->and(array_column($rows, 'name'))->toBe($expectedRuntimes);
        });
    }
});

it('combines search, project and group selections with status on individual runtimes', function () {
    $store = Project::factory()->create(['name' => 'Store', 'slug' => 'store', 'logo_path' => 'projects/store-logo.png']);
    $backOffice = Project::factory()->create(['name' => 'Back office', 'slug' => 'back-office']);
    $site = Project::factory()->create(['name' => 'Site', 'slug' => 'site']);
    $commerce = ProjectGroup::query()->create(['name' => 'Commerce']);
    $platform = ProjectGroup::query()->create(['name' => 'Platform']);
    $publishing = ProjectGroup::query()->create(['name' => 'Publishing']);
    $store->projectGroups()->attach([$commerce->id, $platform->id]);
    $backOffice->projectGroups()->attach($platform->id);
    $site->projectGroups()->attach($publishing->id);

    fleetReport($store, [], [
        'php' => fleetRuntime('8.3.8', '8.3', '2026-12-15'),
        'node' => fleetRuntime('22', '22', '2027-08-01'),
    ]);
    fleetReport($backOffice, [], ['php' => fleetRuntime('8.3.7', '8.3', '2027-01-02')]);
    fleetReport($site, [], ['php' => fleetRuntime('8.3.6', '8.3', '2027-01-02')]);

    $this->actingAs(fleetReader())->get(route('fleet.view', [
        'view' => 'eol',
        'search' => 'PHP 8.3',
        'project' => 'store,back-office',
        'group' => $commerce->public_id.','.$publishing->public_id,
        'status' => 'ending',
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('calendar.filters.project', ['store', 'back-office'])
        ->where('calendar.filters.group', [$commerce->public_id, $publishing->public_id])
        ->where('calendar.filters.status', 'ending')
        ->has('calendar.projects', 3)
        ->has('calendar.groups', 3)
        ->has('calendar.rows.data', 1)
        ->where('calendar.rows.data.0.name', 'php')
        ->where('calendar.rows.data.0.project.slug', 'store')
        ->where('calendar.rows.data.0.project.logoUrl', $store->logoUrl())
        ->where('calendar.rows.data.0.project.groups', [
            ['value' => $commerce->public_id, 'label' => 'Commerce'],
            ['value' => $platform->public_id, 'label' => 'Platform'],
        ])
        ->reloadOnly('calendar', fn (Assert $reload) => $reload
            ->missing('view')
            ->missing('readiness')
            ->missing('advisories')
            ->has('calendar.rows.data', 1)));
});

it('uses inclusive UTC deadline bounds and keeps the status filter independent', function (array $filters, array $expected) {
    $deadlines = [
        'overdue' => ['2026-11-06', null],
        'today' => ['2026-11-07', null],
        'thirty' => ['2026-12-07', null],
        'thirty-one' => ['2026-12-08', null],
        'ninety' => ['2027-02-05', null],
        'ninety-one' => [null, '2027-02-06'],
        'one-eighty' => ['2027-05-06', null],
        'one-eighty-one' => ['2027-05-07', null],
        'year' => ['2027-11-07', null],
        'later' => ['2027-11-08', null],
    ];

    foreach ($deadlines as $slug => [$security, $active]) {
        fleetReport(Project::factory()->create(['slug' => $slug]), [], ['php' => fleetRuntime('8.3', '8.3', $security, $active)]);
    }

    $this->actingAs(fleetReader())->get(route('fleet.view', ['view' => 'eol', ...$filters]))
        ->assertInertia(function (Assert $page) use ($expected): void {
            $rows = $page->toArray()['props']['calendar']['rows']['data'];

            expect(array_column(array_column($rows, 'project'), 'slug'))->toBe($expected);
        });
})->with([
    'overdue excludes today' => [['deadline' => 'overdue'], ['overdue']],
    'within 30 days' => [['deadline' => 'imminent'], ['today', 'thirty']],
    'within 90 days' => [['deadline' => 'upcoming'], ['today', 'thirty', 'thirty-one', 'ninety']],
    'overdue or near the end of security support' => [['deadline' => 'near-or-ended'], ['overdue', 'today', 'thirty', 'thirty-one', 'ninety', 'one-eighty']],
    'within one calendar year' => [['deadline' => 'year'], ['today', 'thirty', 'thirty-one', 'ninety', 'ninety-one', 'one-eighty', 'one-eighty-one', 'year']],
    'inclusive custom range' => [['deadline' => 'custom', 'from' => '2026-12-07', 'to' => '2026-12-08'], ['thirty', 'thirty-one']],
    'unknown security status with an active deadline' => [['status' => 'unknown', 'deadline' => 'year'], ['ninety-one']],
    'ended' => [['status' => 'ended'], ['overdue']],
    'ending soon' => [['status' => 'ending'], ['today', 'thirty', 'thirty-one', 'ninety', 'one-eighty']],
    'supported' => [['status' => 'supported'], ['one-eighty-one', 'year', 'later']],
]);

it('distinguishes no support dates from no results and ignores malformed URL filter values', function () {
    $project = Project::factory()->create(['slug' => 'store']);
    $this->actingAs(fleetReader())->get(route('fleet.view', ['view' => 'eol', 'search' => 'absent']))
        ->assertInertia(fn (Assert $page) => $page->where('calendar.hasRows', false)->has('calendar.rows.data', 0));

    fleetReport($project, [], ['php' => fleetRuntime('8.3', '8.3', '2026-12-31')]);

    $this->get(route('fleet.view', ['view' => 'eol', 'search' => 'absent']))
        ->assertInertia(fn (Assert $page) => $page->where('calendar.hasRows', true)->has('calendar.rows.data', 0));

    $this->get(route('fleet.view', [
        'view' => 'eol', 'deadline' => 'custom', 'from' => '2026-11-31', 'to' => '2026-12-01',
        'status' => ['ended'], 'group' => ['malformed'], 'sort' => 'invalid',
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('calendar.filters.deadline', 'all')
        ->where('calendar.filters.status', null)
        ->where('calendar.filters.group', [])
        ->where('calendar.filters.sort', 'deadline')
        ->has('calendar.rows.data', 1));
});

it('filters and sorts before paginating the calendar and keeps filters in its links', function () {
    for ($position = 1; $position <= 12; $position++) {
        fleetReport(Project::factory()->create(['name' => 'Store '.$position]), [], [
            'php' => fleetRuntime('8.3', '8.3', '2026-12-31'),
            'node' => fleetRuntime('22', '22', '2027-08-01'),
        ]);
    }

    $this->actingAs(fleetReader())->get(route('fleet.view', [
        'view' => 'eol', 'search' => 'php', 'per_page' => 10, 'sort' => 'name', 'page' => 2,
    ]))->assertInertia(fn (Assert $page) => $page
        ->where('calendar.rows.total', 12)
        ->where('calendar.rows.current_page', 2)
        ->has('calendar.rows.data', 2)
        ->where('calendar.rows.data.0.project.name', 'Store 11')
        ->where('calendar.rows.prev_page_url', fn (string $url): bool => str_contains($url, 'search=php')));
});

it('only shows the projects the user may see', function (string $view) {
    $administrator = fleetAdmin();
    $runtimes = ['php' => fleetRuntime('8.1.0', '8.1', '2025-12-31')];
    $checks = [
        'laravel-next-blocker' => [],
        'composer-abandoned' => [fleetFinding('composer-abandoned', 'warn', 'high', 'swiftmailer/swiftmailer', ['package' => 'swiftmailer/swiftmailer', 'lockedVersion' => '6.3.0', 'replacement' => null])],
    ];
    fleetReport(Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']), $checks, [...$runtimes, 'laravel' => fleetRuntime('13.0.0', '13', '2028-03-17')]);
    fleetReport(Project::factory()->create(['name' => 'Secret', 'slug' => 'secret', 'visibility' => ProjectVisibilityEnum::Admins]), $checks, [...$runtimes, 'laravel' => fleetRuntime('13.0.0', '13', '2028-03-17')]);

    $slugs = fn (Assert $page): array => match ($view) {
        'readiness' => array_column(array_column($page->toArray()['props']['readiness']['projects'], 'project'), 'slug'),
        'advisories' => array_column($page->toArray()['props']['advisories'][0]['projects'], 'slug'),
        default => array_values(array_unique(array_column(array_column($page->toArray()['props']['calendar']['rows']['data'], 'project'), 'slug'))),
    };

    $this->actingAs(fleetReader())->get(route('fleet.view', $view))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => expect($slugs($page))->toBe(['shop']));

    $this->actingAs($administrator)->get(route('fleet.view', $view))
        ->assertInertia(fn (Assert $page) => expect($slugs($page))->toBe(['secret', 'shop']));
})->with(['readiness', 'advisories', 'eol']);

it('scopes calendar options to visible projects and their groups on full and partial visits', function () {
    $administrator = fleetAdmin();
    $visible = Project::factory()->create(['name' => 'Visible', 'slug' => 'visible']);
    $hidden = Project::factory()->create(['name' => 'Hidden', 'slug' => 'hidden', 'visibility' => ProjectVisibilityEnum::Admins]);
    $shared = ProjectGroup::query()->create(['name' => 'Shared group']);
    $private = ProjectGroup::query()->create(['name' => 'Private group']);
    $visible->projectGroups()->attach($shared->id);
    $hidden->projectGroups()->attach([$private->id, $shared->id]);
    $runtime = ['php' => fleetRuntime('8.3', '8.3', '2026-12-31')];
    fleetReport($visible, [], $runtime);
    fleetReport($hidden, [], $runtime);

    $url = route('fleet.view', ['view' => 'eol', 'project' => 'hidden', 'group' => $private->public_id]);
    $this->actingAs(fleetReader())->get($url)
        ->assertInertia(fn (Assert $page) => $page
            ->where('calendar.projects', [['value' => 'visible', 'label' => 'Visible']])
            ->where('calendar.groups', [['value' => $shared->public_id, 'label' => 'Shared group']])
            ->where('calendar.hasRows', true)
            ->has('calendar.rows.data', 0)
            ->reloadOnly('calendar', fn (Assert $reload) => $reload
                ->where('calendar.projects', [['value' => 'visible', 'label' => 'Visible']])
                ->where('calendar.groups', [['value' => $shared->public_id, 'label' => 'Shared group']])
                ->has('calendar.rows.data', 0)));

    $this->actingAs($administrator)->get($url)
        ->assertInertia(fn (Assert $page) => $page
            ->has('calendar.projects', 2)
            ->has('calendar.groups', 2)
            ->where('calendar.groups.0.value', $private->public_id)
            ->has('calendar.rows.data', 1)
            ->where('calendar.rows.data.0.project.slug', 'hidden'));
});

it('requires can-show-projects', function () {
    $this->get(route('fleet.show'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('fleet.show'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('fleet.view', 'eol'))->assertForbidden();
});

it('returns 404 for an unknown fleet view', function () {
    $this->actingAs(fleetReader())->get('/fleet/unknown')->assertNotFound();
});

it('caps the fleet project and blocker previews and keeps their total counts', function () {
    $project = Project::factory()->create(['name' => 'Z storefront']);
    $blockers = array_map(fn (int $number): array => fleetFinding('laravel-next-blocker', 'fail', 'medium', 'package/example-'.$number), range(1, 24));
    fleetReport($project, ['laravel-next-blocker' => $blockers], ['laravel' => fleetRuntime('13.1.0', '13', '2028-03-17')]);
    fleetReport(Project::factory()->create(['name' => 'A portfolio']), ['laravel-next-blocker' => []], ['laravel' => fleetRuntime('13.1.0', '13', '2028-03-17')]);
    foreach (range(1, 51) as $position) {
        Project::factory()->create(['name' => sprintf('Other project %02d', $position)]);
    }

    $response = $this->actingAs(fleetReader())->get(route('fleet.show'))
        ->assertInertia(fn (Assert $page) => $page->has('readiness.projects', 50)
            ->where('projectPage.total', 53)->where('readiness.targets', [['targetMajor' => 14, 'ready' => 1, 'total' => 2]])->where('readiness.projects.0.blockerCount', 24)
            ->has('readiness.projects.0.blockers', 20));

    $this->get($response->inertiaProps()['projectPage']['next'])->assertInertia(fn (Assert $page) => $page
        ->has('readiness.projects', 3)->where('projectPage.total', 53)->where('readiness.targets', [['targetMajor' => 14, 'ready' => 1, 'total' => 2]])->where('projectPage.next', null));

    $this->get(route('fleet.show', ['status' => 'ready']))->assertInertia(fn (Assert $page) => $page
        ->has('readiness.projects', 1)->where('readiness.projects.0.project.name', 'A portfolio')
        ->where('readiness.readyCount', 1)->where('readiness.blockedCount', 1)
        ->where('readiness.projectTotal', 53)->where('readiness.blockerPackages', 24));

});

it('counts advisory exposure across the portfolio and caps the affected project preview', function () {
    Project::factory()->count(35)->create();
    $advisory = fleetFinding('composer-advisories', 'fail', 'high', 'example/package', ['package' => 'example/package'], 'GHSA-fleet');

    foreach (range(1, 22) as $position) {
        $project = Project::factory()->create(['name' => sprintf('ZZ Fleet %02d', $position)]);
        fleetReport($project, ['composer-advisories' => [$advisory]]);
    }

    $this->actingAs(fleetReader())->get(route('fleet.view', 'advisories'))->assertInertia(fn (Assert $page) => $page
        ->has('advisories', 1)->where('advisories.0.advisoryId', 'GHSA-fleet')
        ->has('advisories.0.projects', 20)->where('advisories.0.projectCount', 22)
        ->where('advisoryCoverage', ['shown' => 20, 'total' => 22]));
});
