<?php

declare(strict_types=1);

use App\Actions\RotateProjectTokenAction;
use App\Enums\FindingDismissalKindEnum;
use App\Enums\FindingEventEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\AlertLog;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The finding lifecycle (#18) end to end: pushed reports move it, alerts follow it, the
 * Findings tab shows it, and findings are dismissed with a reason and an optional last day.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2026-11-05 12:00:00');
});

function lifecycleUser(RoleEnum $role = RoleEnum::Admin): User
{
    return assignTestRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']), $role->value);
}

/**
 * Pushes a report through `POST /api/v1/reports`: `[checkId => [[subject, severity, details?], …]]`.
 *
 * @param  array<string, list<array{0: string, 1: string, 2?: array<string, mixed>}>>  $checks
 */
function pushLifecycleReport(string $token, array $checks): void
{
    test()->postJson(route('api.v1.reports.store'), [
        'protocolVersion' => 1,
        'batchId' => (string) Str::uuid(),
        'sentAt' => Date::now()->toIso8601ZuluString(),
        'report' => [
            'schemaVersion' => 1,
            'checks' => array_map(fn (string $checkId, array $findings): array => [
                'checkId' => $checkId,
                'name' => Str::headline($checkId),
                'status' => $findings === [] ? 'pass' : 'fail',
                'findings' => array_map(fn (array $finding): array => [
                    'checkId' => $checkId, 'severity' => $finding[1], 'status' => 'fail', 'subject' => $finding[0],
                    'message' => 'Known vulnerability', 'fixHint' => 'composer update '.$finding[0], 'evidenceUrl' => null,
                    'fingerprint' => hash('sha256', $checkId."\0".$finding[0]."\0"),
                    'details' => $finding[2] ?? [],
                ], $findings),
            ], array_keys($checks), $checks),
            'upgradePlan' => [],
        ],
    ], ['Authorization' => 'Bearer '.$token])->assertCreated();
}

/**
 * @return array{0: Project, 1: string}
 */
function lifecycleProject(): array
{
    $project = Project::factory()->create(['slug' => 'shop']);

    return [$project, app(RotateProjectTokenAction::class)->execute($project)];
}

/**
 * The finding and severity alerts so far.
 *
 * @return list<string>
 */
function alertEvents(): array
{
    return AlertLog::query()->whereIn('event', ['finding.new', 'finding.resolved', 'project.worsened', 'project.recovered'])->orderBy('id')->pluck('event')->map(fn (mixed $event): string => (string) $event)->all();
}

it('raises no resolved or recovered alerts for a push with fewer checks, and alerts only on a real fix', function () {
    [$project, $token] = lifecycleProject();

    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']], 'npm-audit' => [['left-pad', 'critical']]]);
    // The standalone CLI runs composer-audit only: left-pad is unchecked, not fixed.
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']]]);

    expect(alertEvents())->toBe([])
        ->and($project->findings()->where('status', 'open')->count())->toBe(2);

    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']], 'npm-audit' => []]);

    expect(alertEvents())->toBe(['finding.resolved', 'project.recovered']);

    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']], 'npm-audit' => [['left-pad', 'critical']]]);

    expect(alertEvents())->toBe(['finding.resolved', 'project.recovered', 'finding.new', 'project.worsened']);
});

it('lists open findings from unchecked checks and resolved ones on the Findings tab, with their lifecycle', function () {
    [$project, $token] = lifecycleProject();

    Date::setTestNow('2026-11-01 08:00:00');
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high'], ['b/b', 'low']], 'npm-audit' => [['left-pad', 'medium']]]);
    Date::setTestNow('2026-11-04 08:00:00');
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']]]);
    Date::setTestNow('2026-11-05 12:00:00');

    $this->actingAs(lifecycleUser(RoleEnum::Reader))
        ->get(route('projects.view', ['project' => 'shop', 'view' => 'findings', 'status' => 'all']))
        ->assertInertia(fn (Assert $page) => $page->component('projects/show')
            ->has('findingInbox.findings.data', 3)
            ->where('findingInbox.findings.data.0.subject', 'a/a')
            ->has('findingInbox.findings.data.0.category')
            ->where('findingInbox.findings.data.0.lifecycle.status', 'open')
            ->where('findingInbox.findings.data.0.lifecycle.firstSeenAt', '2026-11-01T08:00:00+00:00')
            ->where('findingInbox.findings.data.0.lifecycle.lastSeenAt', '2026-11-04T08:00:00+00:00')
            ->where('findingInbox.findings.data.1.subject', 'left-pad')
            ->where('findingInbox.findings.data.1.lifecycle.status', 'open')
            ->where('findingInbox.findings.data.2.subject', 'b/b')
            ->where('findingInbox.findings.data.2.lifecycle.status', 'resolved')
            ->where('findingInbox.findings.data.2.lifecycle.resolvedAt', '2026-11-04T08:00:00+00:00')
            ->where('findingInbox.findings.data.2.lifecycle.history.1.event', 'resolved')
            ->has('findingFixes', fn (Assert $fixes) => $fixes->has('npm-audit|left-pad|')->etc())
            ->where('canDismissFindings', false));

    // Other tabs do not pay for the lifecycle.
    $this->actingAs(lifecycleUser(RoleEnum::Reader))
        ->get(route('projects.show', 'shop'))
        ->assertInertia(fn (Assert $page) => $page->where('findingInbox', null));
});

it('dismisses a finding with each kind, preserves its history and mutes its alerts until restored', function (FindingDismissalKindEnum $kind) {
    [$project, $token] = lifecycleProject();
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'critical'], ['b/b', 'low']]]);
    $finding = Finding::query()->where('fingerprint', hash('sha256', "composer-audit\0a/a\0"))->sole();
    $admin = lifecycleUser();

    $this->actingAs($admin)
        ->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => true, 'kind' => $kind->value, 'reason' => 'Not reachable from user input', 'until' => '2026-12-31'])
        ->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    expect($finding->fresh())->dismissed_reason->toBe('Not reachable from user input')
        ->dismissed_kind->toBe($kind)
        ->dismissed_until->toDateString()->toBe('2026-12-31')
        ->dismissed_by_user_id->toBe($admin->id);

    // Gone and back while dismissed: no finding alerts, no severity change.
    pushLifecycleReport($token, ['composer-audit' => [['b/b', 'low']]]);
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'critical'], ['b/b', 'low']]]);

    expect(alertEvents())->toBe([]);

    $this->actingAs($admin)
        ->get(route('projects.view', ['project' => 'shop', 'view' => 'findings', 'status' => 'all']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canDismissFindings', true)
            ->where('findingInbox.findings.data.0.subject', 'a/a')
            ->where('findingInbox.findings.data.0.lifecycle.status', 'dismissed')
            ->where('findingInbox.findings.data.0.lifecycle.reopenedCount', 1)
            ->where('findingInbox.findings.data.0.lifecycle.dismissal.kind', $kind->value)
            ->where('findingInbox.findings.data.0.lifecycle.dismissal.reason', 'Not reachable from user input')
            ->where('findingInbox.findings.data.0.lifecycle.dismissal.until', '2026-12-31')
            ->where('findingInbox.findings.data.0.lifecycle.dismissal.by', 'Ada Lovelace')
            ->where('findingInbox.findings.data.0.lifecycle.history.1.event', 'dismissed')
            ->where('findingInbox.findings.data.0.lifecycle.history.1.dismissalKind', $kind->value)
            ->where('findingInbox.findings.data.0.lifecycle.history.1.by', 'Ada Lovelace'));

    $this->actingAs($admin)
        ->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => false])
        ->assertRedirect();

    expect($finding->fresh())->dismissed_at->toBeNull()->dismissed_reason->toBeNull()->dismissed_kind->toBeNull()
        ->dismissed_severity->toBeNull()->dismissed_details_hash->toBeNull()
        ->and($finding->events()->pluck('event')->map->value->all())->toBe(['opened', 'dismissed', 'resolved', 'reopened', 'undismissed']);
})->with(FindingDismissalKindEnum::cases());

it('needs can-dismiss-findings, a reason, a last day from today on and a finding of the project', function () {
    [$project, $token] = lifecycleProject();
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high']]]);
    $finding = Finding::query()->sole();
    $other = Project::factory()->create();

    $this->actingAs(lifecycleUser(RoleEnum::Reader))
        ->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => true, 'reason' => 'x'])
        ->assertForbidden();

    $this->actingAs(lifecycleUser())
        ->patch(route('projects.findings.update', [$other, $finding]), ['is_dismissed' => true, 'reason' => 'x'])
        ->assertForbidden();

    $this->actingAs(lifecycleUser())
        ->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => true, 'reason' => '', 'until' => '2026-11-04'])
        ->assertSessionHasErrors(['kind', 'reason', 'until']);

    $this->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => true, 'kind' => 'unknown', 'reason' => 'Accepted'])
        ->assertSessionHasErrors('kind');

    expect($finding->fresh()->dismissed_at)->toBeNull();
});

it('writes dismissing and restoring a finding to the activity log', function () {
    [$project, $token] = lifecycleProject();
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'critical']]]);
    $finding = Finding::query()->sole();
    $admin = lifecycleUser();

    $this->actingAs($admin)->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => true, 'kind' => 'accepted_risk', 'reason' => 'Not reachable from user input', 'until' => '2026-12-31']);
    $this->actingAs($admin)->patch(route('projects.findings.update', [$project, $finding]), ['is_dismissed' => false]);

    // #431: dismissals were only in the finding's own history.
    expect(Activity::query()->whereIn('event', ['finding_dismissed', 'finding_restored'])->orderBy('id')->pluck('event')->all())
        ->toBe(['finding_dismissed', 'finding_restored']);
    $properties = Activity::query()->where('event', 'finding_dismissed')->sole()->properties;
    expect($properties->get('dismissal_kind'))->toBe('accepted_risk')
        ->and($properties->get('finding_id'))->toBe($finding->public_id);
});

it('resurfaces a finding once on worsening or changed affected details and alerts as for a new finding', function (string $severity, array $details, string $reason) {
    [$project, $token] = lifecycleProject();
    $originalDetails = ['package' => 'a/a', 'lockedVersion' => '1.0.0', 'affectedVersions' => '<2.0.0'];
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high', $originalDetails]]]);
    $finding = Finding::query()->sole();

    $this->actingAs(lifecycleUser())->patch(route('projects.findings.update', [$project, $finding]), [
        'is_dismissed' => true, 'kind' => 'accepted_risk', 'reason' => 'Accepted at the current exposure',
    ])->assertSessionHasNoErrors();

    // Key order and a severity dip don't change the state the user originally accepted.
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'low', array_reverse($originalDetails, true)]]]);
    pushLifecycleReport($token, ['composer-audit' => [['a/a', 'high', $originalDetails]]]);

    expect(alertEvents())->toBe([])
        ->and($finding->fresh()->dismissed_kind)->toBe(FindingDismissalKindEnum::AcceptedRisk)
        ->and($finding->events()->count())->toBe(2);

    pushLifecycleReport($token, ['composer-audit' => [['a/a', $severity, [...$originalDetails, ...$details]]]]);
    pushLifecycleReport($token, ['composer-audit' => [['a/a', $severity, [...$originalDetails, ...$details]]]]);

    $event = $finding->events()->where('event', FindingEventEnum::Resurfaced)->sole();
    $activity = Activity::query()->where('event', 'finding_resurfaced')->sole();

    expect($finding->fresh())->dismissed_at->toBeNull()->dismissed_kind->toBeNull()->severity->toBe($severity)
        ->and($finding->events()->count())->toBe(3)
        ->and($event)->reason->toBe($reason)->dismissal_kind->toBe(FindingDismissalKindEnum::AcceptedRisk)->user_id->toBeNull()
        ->and($event->health_report_id)->not->toBeNull()
        ->and($activity->properties->get('dismissal_kind'))->toBe('accepted_risk')
        ->and($activity->causer_id)->toBeNull()
        ->and(alertEvents())->toBe(['finding.new', 'project.worsened']);
})->with([
    'severity' => ['critical', [], 'resurfaced: severity increased from high to critical'],
    'locked version' => ['high', ['lockedVersion' => '1.1.0'], 'resurfaced: affected details changed'],
    'affected package' => ['high', ['package' => 'b/b'], 'resurfaced: affected details changed'],
    'affected range' => ['high', ['affectedVersions' => '<2.1.0'], 'resurfaced: affected details changed'],
]);

it('returns a snoozed finding after its inclusive last day and alerts once on the next report that sees it', function () {
    [$project, $token] = lifecycleProject();
    $checks = ['composer-audit' => [['a/a', 'high']]];
    pushLifecycleReport($token, $checks);
    $finding = Finding::query()->sole();

    $this->actingAs(lifecycleUser())->patch(route('projects.findings.update', [$project, $finding]), [
        'is_dismissed' => true, 'kind' => 'fixed_elsewhere', 'reason' => 'Waiting for rollout', 'until' => '2026-11-06',
    ])->assertSessionHasNoErrors();

    Date::setTestNow('2026-11-06 23:59:00');
    pushLifecycleReport($token, $checks);
    expect(alertEvents())->toBe([]);

    Date::setTestNow('2026-11-07 00:01:00');
    expect($project->findings()->active()->exists())->toBeTrue();
    pushLifecycleReport($token, $checks);
    pushLifecycleReport($token, $checks);

    expect($finding->fresh()->dismissed_at)->toBeNull()
        ->and($finding->events()->where('event', FindingEventEnum::Resurfaced)->sole()->reason)->toBe('resurfaced: snooze expired')
        ->and(alertEvents())->toBe(['finding.new']);
});

it('reconciles all open findings across batches and keeps findings from unchecked checks', function () {
    [$project, $token] = lifecycleProject();
    $findings = array_map(fn (int $number): array => ['example/package-'.$number, 'high'], range(1, 205));
    pushLifecycleReport($token, ['composer-audit' => $findings, 'npm-audit' => [['left-pad', 'critical']]]);
    pushLifecycleReport($token, ['composer-audit' => [$findings[204]]]);

    expect($project->findings()->where('status', 'resolved')->count())->toBe(204)
        ->and($project->findings()->where('status', 'open')->count())->toBe(2)
        ->and($project->findings()->where('status', 'open')->pluck('severity')->all())->toEqualCanonicalizing(['high', 'critical']);
});
