<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

/** The Findings tab on the server: pages, filters, saved view counts and links to one finding. */
beforeEach(function (): void {
    $this->travelTo('2026-12-01 10:00:00');
    $this->seed(PermissionSeeder::class);
    $this->user = assignTestRole(User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin']), RoleEnum::Admin->value);
    $this->actingAs($this->user);
    $this->project = Project::factory()->create(['slug' => 'shop']);
});

/** @param array<string, mixed> $attributes */
function inboxFinding(Project $project, string $subject, array $attributes = [], string $severity = 'high', string $checkId = 'composer-audit', string $message = 'Known vulnerability'): Finding
{
    $finding = new Finding;
    $finding->forceFill([
        'project_id' => $project->id,
        'fingerprint' => hash('sha256', $subject),
        'check_id' => $checkId,
        'severity' => $severity,
        'status' => 'open',
        'finding' => ['checkName' => 'Audit', 'checkId' => $checkId, 'severity' => $severity, 'status' => 'fail', 'subject' => $subject, 'message' => $message, 'fixHint' => '', 'evidenceUrl' => null],
        'first_seen_at' => now()->subWeek(),
        'last_seen_at' => now(),
        ...$attributes,
    ])->save();

    return $finding;
}

/** @param array<string, mixed> $query */
function findingInboxProps(Project $project, array $query = []): array
{
    return test()->get(route('projects.view', [$project->slug, 'findings', ...$query]))->assertOk()->inertiaProps();
}

/** @param array<string, mixed> $query */
function inboxSubjects(Project $project, array $query): array
{
    return array_column(findingInboxProps($project, $query)['findingInbox']['findings']['data'], 'subject');
}

it('sends one page of findings with the fixes of that page', function () {
    $subjects = array_map(fn (int $number): string => sprintf('package/%02d', $number), range(1, 25));

    foreach ($subjects as $subject) {
        inboxFinding($this->project, $subject);
    }

    $props = findingInboxProps($this->project, ['page' => 2]);
    $findings = $props['findingInbox']['findings'];

    expect($findings)->toMatchArray(['total' => 25, 'per_page' => 20, 'current_page' => 2, 'last_page' => 2])
        ->and([...inboxSubjects($this->project, ['page' => 1]), ...array_column($findings['data'], 'subject')])->toBe($subjects)
        ->and($props['findingFixes'])->toHaveCount(5)
        ->and($findings['first_page_url'])->toContain('/projects/shop/findings?page=1');

    // Triage can empty the last page: the list then ends one page earlier.
    expect(findingInboxProps($this->project, ['page' => 9])['findingInbox']['findings']['current_page'])->toBe(2);
});

it('filters the findings by the query', function (array $query, array $expected) {
    inboxFinding($this->project, 'mine/new', ['assigned_user_id' => $this->user->id, 'first_seen_at' => now()->subHours(2)]);
    inboxFinding($this->project, 'other/low', severity: 'low', checkId: 'npm-audit', message: '100% Broken');
    inboxFinding($this->project, 'dismissed/false', ['dismissed_at' => now(), 'dismissed_kind' => 'false_positive']);
    inboxFinding($this->project, 'resolved/one', ['status' => 'resolved', 'resolved_at' => now()]);
    $query = array_map(fn (string $value): string => str_replace('ME', $this->user->public_id, $value), $query);

    expect(inboxSubjects($this->project, $query))->toEqualCanonicalizing($expected);
})->with([
    'open by default' => [[], ['mine/new', 'other/low']],
    'all' => [['status' => 'all'], ['mine/new', 'other/low', 'dismissed/false', 'resolved/one']],
    'resolved' => [['status' => 'resolved'], ['resolved/one']],
    'dismissal kind alone' => [['dismissal_kind' => 'false_positive'], ['dismissed/false']],
    'another dismissal kind' => [['dismissal_kind' => 'accepted_risk'], []],
    'assigned to me' => [['assigned' => 'me'], ['mine/new']],
    'assignee' => [['assignee' => 'ME'], ['mine/new']],
    'assigned or unassigned' => [['assignee' => 'ME,none'], ['mine/new', 'other/low']],
    'unassigned' => [['assignee' => 'none'], ['other/low']],
    'new' => [['new' => '24h'], ['mine/new']],
    'severity' => [['severity' => 'low'], ['other/low']],
    'check' => [['check' => 'npm-audit'], ['other/low']],
    'category' => [['category' => 'infrastructure'], []],
    'search ignores case and wildcards' => [['search' => '100% broken'], ['other/low']],
    'unknown values' => [['status' => 'nope', 'severity' => 'nope', 'assignee' => 'nope'], ['mine/new', 'other/low']],
]);

it('counts the saved views and lists the filter options from every finding, not from the page', function () {
    inboxFinding($this->project, 'mine/new', ['assigned_user_id' => $this->user->id, 'first_seen_at' => now()->subHours(2)]);
    inboxFinding($this->project, 'other/low', checkId: 'npm-audit');
    inboxFinding($this->project, 'resolved/one', ['status' => 'resolved', 'resolved_at' => now()]);

    $inbox = findingInboxProps($this->project, ['search' => 'nothing matches'])['findingInbox'];

    expect($inbox['findings']['data'])->toBe([])
        ->and($inbox['counts'])->toBe(['all' => 3, 'open' => 2, 'mine' => 1, 'new' => 1])
        ->and(array_column($inbox['checks'], 'id'))->toEqualCanonicalizing(['composer-audit', 'npm-audit'])
        ->and($inbox['assignees'])->toBe([['id' => $this->user->public_id, 'name' => 'Ada Admin']]);
});

it('reports when check filter options are capped', function () {
    foreach (range(1, 101) as $position) {
        inboxFinding($this->project, 'check '.$position, checkId: 'check-'.$position);
    }

    $inbox = findingInboxProps($this->project)['findingInbox'];

    expect($inbox['checks'])->toHaveCount(100)
        ->and($inbox['checkOptionsTotal'])->toBe(101);
});

it('sorts by assignee name, the unassigned last when ascending', function () {
    $zoe = User::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Tester']);
    inboxFinding($this->project, 'none');
    inboxFinding($this->project, 'zoe', ['assigned_user_id' => $zoe->id]);
    inboxFinding($this->project, 'ada', ['assigned_user_id' => $this->user->id]);

    expect(inboxSubjects($this->project, ['sort' => 'assignee', 'direction' => 'asc']))->toBe(['ada', 'zoe', 'none'])
        ->and(inboxSubjects($this->project, ['sort' => 'assignee', 'direction' => 'desc']))->toBe(['none', 'zoe', 'ada']);
});

it('sends a linked finding that is not on the page, with its fix', function () {
    $linked = inboxFinding($this->project, 'dismissed/one', ['dismissed_at' => now()]);
    $key = 'composer-audit|dismissed/one|';

    foreach ([$linked->fingerprint, $key] as $reference) {
        $props = findingInboxProps($this->project, ['finding' => $reference]);

        expect($props['findingInbox']['findings']['data'])->toBe([])
            ->and($props['linkedFinding']['subject'])->toBe('dismissed/one')
            ->and($props['findingFixes'])->toHaveKey($key);
    }

    $foreign = inboxFinding(Project::factory()->create(), 'foreign/one');
    expect(findingInboxProps($this->project, ['finding' => $foreign->fingerprint])['linkedFinding'])->toBeNull();
    $this->get(route('projects.view', ['shop', 'findings']).'?finding[]=x')->assertOk();
});

it('bounds eager finding history and pages older events without exposing an internal id', function () {
    $finding = inboxFinding($this->project, 'history/example');

    foreach (range(1, 23) as $position) {
        $finding->events()->create(['event' => 'opened', 'reason' => 'Event '.$position, 'occurred_at' => now()]);
    }

    $props = findingInboxProps($this->project);
    $summary = $props['findingInbox']['findings']['data'][0]['lifecycle'];
    expect($summary['history'])->toHaveCount(20)
        ->and($summary['history'][0])->not->toHaveKey('id')
        ->and($summary['history'][0]['reason'])->toBe('Event 4');

    $linked = findingInboxProps($this->project, [
        'finding' => $finding->fingerprint,
        'finding_history' => $summary['olderHistoryCursor'],
    ])['linkedFinding']['lifecycle'];

    expect(array_column($linked['history'], 'reason'))->toBe(['Event 1', 'Event 2', 'Event 3'])
        ->and($linked['olderHistoryCursor'])->toBeNull();
});
