<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RotateProjectTokenAction;
use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Ai\Tools\CompareReportsTool;
use App\Ai\Tools\GetLatestReportTool;
use App\Ai\Tools\GetReportHistoryTool;
use App\Ai\Tools\GetRuntimeSummaryTool;
use App\Ai\Tools\GetScheduleStatusTool;
use App\Ai\Tools\GetUpgradePlanTool;
use App\Ai\Tools\ListAlertMutesTool;
use App\Ai\Tools\ListExceptionGroupsTool;
use App\Ai\Tools\ListProjectsTool;
use App\Ai\Tools\SearchFindingsTool;
use App\Data\ApiKeyData;
use App\Enums\AiToolKindEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Enums\SeverityEnum;
use App\Models\AlertLog;
use App\Models\ExceptionGroup;
use App\Models\HealthReport;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Models\RuntimeAggregate;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\AssistantQueryService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;

/**
 * The assistant tools (#17, #234, #320), called directly and over the MCP server: what the read
 * tools return, the permission check, and that no token, API key, user data or path ever reaches
 * the data sent to the provider or to an MCP client, from a read or a write tool.
 */

/** Every read tool class, in the order of ExcubiaAssistantAgent::TOOLS. */
const ALL_ASSISTANT_TOOLS = [ListProjectsTool::class, SearchFindingsTool::class, GetLatestReportTool::class, CompareReportsTool::class, GetReportHistoryTool::class, GetUpgradePlanTool::class, ListExceptionGroupsTool::class, GetRuntimeSummaryTool::class, GetScheduleStatusTool::class, ListAlertMutesTool::class];
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

function toolUser(RoleEnum $role = RoleEnum::Reader): User
{
    $user = assignTestRole(User::factory()->create(), $role->value);

    if (! $user->hasPermissionTo(PermissionEnum::CanUseAi->value)) {
        $user->givePermissionTo(PermissionEnum::CanUseAi->value);
    }

    return $user;
}

/**
 * @param  list<array<string, mixed>>  $findings
 */
function toolReport(Project $project, string $receivedAt, array $findings, array $upgradePlan = []): HealthReport
{
    return $project->healthReports()->create([
        'batch_id' => (string) Str::uuid(),
        'received_at' => $receivedAt,
        'generated_at' => $receivedAt,
        'worst_severity' => $findings === [] ? null : SeverityEnum::from($findings[0]['severity']),
        'report' => [
            'schemaVersion' => 1,
            'checks' => [['checkId' => 'composer-audit', 'name' => 'Composer audit', 'status' => $findings === [] ? 'pass' : 'fail', 'findings' => $findings]],
            'upgradePlan' => $upgradePlan,
        ],
    ]);
}

function toolFinding(string $subject, string $severity, ?string $advisoryId = null, string $status = 'fail'): array
{
    return ['checkId' => 'composer-audit', 'severity' => $severity, 'status' => $status, 'subject' => $subject, 'message' => "Advisory for {$subject}", 'fixHint' => "composer update {$subject}", 'evidenceUrl' => null, 'advisoryId' => $advisoryId];
}

/**
 * @return array<string, mixed>
 */
function runTool(string $tool, User $user, array $arguments = []): array
{
    return json_decode((string) (new $tool($user))->handle(new Request($arguments)), true);
}

it('lists the projects with their latest report summary', function () {
    $shop = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);
    toolReport($shop, '2026-11-01 08:00:00', [toolFinding('monolog/monolog', 'low')]);
    toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1')]);
    Project::factory()->create(['name' => 'Blog', 'slug' => 'blog']);

    $result = runTool(ListProjectsTool::class, toolUser());

    expect($result['projects'])->toHaveCount(2)
        ->and($result['projects'][0]['slug'])->toBe('blog')
        ->and($result['projects'][0]['latestReport'])->toBeNull()
        ->and($result['projects'][1]['latestReport']['worst_severity'])->toBe('high');
});

it('returns the latest report findings and the upgrade plan of a project', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high'), toolFinding('laravel/framework', 'critical', status: 'pass')], [['stepNumber' => 1, 'message' => 'composer update guzzlehttp/guzzle']]);

    $user = toolUser();
    $report = runTool(GetLatestReportTool::class, $user, ['project' => 'shop']);
    $plan = runTool(GetUpgradePlanTool::class, $user, ['project' => 'shop']);

    expect($report['report']['findings'])->toHaveCount(1)
        ->and($report['report']['findings'][0]['subject'])->toBe('guzzlehttp/guzzle')
        ->and($report['report']['findings'][0]['checkName'])->toBe('Composer audit')
        ->and($plan['upgradePlan'][0]['message'])->toBe('composer update guzzlehttp/guzzle')
        ->and(runTool(GetLatestReportTool::class, $user, ['project' => 'unknown']))->toHaveKey('error');
});

it('pages the findings of the latest report', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-02 08:00:00', array_map(fn (int $number): array => toolFinding("vendor/package-{$number}", 'high'), range(1, 250)));
    $user = toolUser();
    $subjects = [];
    $offset = 0;

    do {
        $report = runTool(GetLatestReportTool::class, $user, ['project' => 'shop', 'offset' => $offset])['report'];
        expect($report['findingCount'])->toBe(250)->and(count($report['findings']))->toBeLessThanOrEqual(100);
        array_push($subjects, ...array_column($report['findings'], 'subject'));
        $offset = $report['nextOffset'];
    } while ($offset !== null);

    expect($subjects)->toBe(array_map(fn (int $number): string => "vendor/package-{$number}", range(1, 250)))
        ->and(runTool(GetLatestReportTool::class, $user, ['project' => 'shop', 'offset' => 900])['report'])->toMatchArray(['findings' => [], 'nextOffset' => null])
        ->and(runTool(GetLatestReportTool::class, $user, ['project' => 'shop', 'offset' => -1]))->toHaveKey('error');
});

it('bounds the size of report results whatever a project pushed', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-01 08:00:00', []);
    toolReport($shop, '2026-11-02 08:00:00', [
        [...toolFinding('vendor/details', 'high'), 'details' => ['files' => array_fill(0, 500, str_repeat('x', 1000))]],
        ...array_map(fn (int $number): array => [...toolFinding("vendor/package-{$number}", 'high'), 'message' => str_repeat('é', 50_000)], range(1, 60)),
    ]);
    $user = toolUser();
    $first = runTool(GetLatestReportTool::class, $user, ['project' => 'shop']);
    $comparison = runTool(CompareReportsTool::class, $user, ['project' => 'shop']);

    expect($first['report']['findings'][0])->toMatchArray(['subject' => 'vendor/details'])->not->toHaveKey('details')
        ->and(mb_strlen($first['report']['findings'][1]['message']))->toBe(2001)
        ->and(strlen((string) json_encode($first, JSON_UNESCAPED_UNICODE)))->toBeLessThan(110_000)
        ->and($first['report']['nextOffset'])->toBe(count($first['report']['findings']))
        ->and($comparison)->toMatchArray(['newCount' => 61, 'resolvedCount' => 0, 'isTruncated' => true])
        ->and(strlen((string) json_encode($comparison, JSON_UNESCAPED_UNICODE)))->toBeLessThan(110_000);
});

it('searches findings across projects by severity, package and advisory', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $blog = Project::factory()->create(['slug' => 'blog']);
    toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1'), toolFinding('monolog/monolog', 'low')]);
    toolReport($blog, '2026-11-01 08:00:00', [toolFinding('guzzlehttp/guzzle', 'medium', 'GHSA-2')]);
    toolReport($blog, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'critical', 'GHSA-3')]);
    $user = toolUser();

    $highOrWorse = runTool(SearchFindingsTool::class, $user, ['minimum_severity' => 'high']);
    $guzzle = runTool(SearchFindingsTool::class, $user, ['package' => 'GUZZLE']);
    $advisory = runTool(SearchFindingsTool::class, $user, ['advisory_id' => 'GHSA-2', 'from' => '2026-10-01', 'to' => '2026-11-30']);

    expect(collect($highOrWorse['findings'])->pluck('advisoryId')->sort()->values()->all())->toBe(['GHSA-1', 'GHSA-3'])
        ->and($guzzle['findings'])->toHaveCount(2)
        ->and($guzzle['isTruncated'])->toBeFalse()
        ->and($advisory['findings'])->toHaveCount(1)
        ->and($advisory['findings'][0]['project'])->toBe('blog');
});

it('compares the latest two reports and returns the history', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    $older = toolReport($shop, '2026-11-01 08:00:00', [toolFinding('monolog/monolog', 'low'), toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1')]);
    $newer = toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1'), toolFinding('symfony/http-kernel', 'medium', 'GHSA-9')]);

    $user = toolUser();
    $comparison = runTool(CompareReportsTool::class, $user, ['project' => 'shop']);
    $explicitComparison = runTool(CompareReportsTool::class, $user, ['project' => 'shop', 'from_report_id' => $older->public_id, 'to_report_id' => $newer->public_id]);
    $history = runTool(GetReportHistoryTool::class, $user, ['project' => 'shop', 'limit' => 5]);

    expect($comparison['from']['id'])->toBe($older->public_id)
        ->and($comparison['to']['id'])->toBe($newer->public_id)
        ->and(collect($comparison['new'])->pluck('subject')->all())->toBe(['symfony/http-kernel'])
        ->and(collect($comparison['resolved'])->pluck('subject')->all())->toBe(['monolog/monolog'])
        ->and($explicitComparison)->toBe($comparison)
        ->and(collect($history['reports'])->pluck('id')->all())->toBe([$newer->public_id, $older->public_id]);
});

it('reads dated findings in bounded pages without losing reports tied on receive time', function () {
    $project = Project::factory()->create();
    $user = toolUser();
    $receivedAt = '2026-11-02 08:00:00';
    $match = toolReport($project, $receivedAt, [toolFinding('vendor/needle', 'low')]);

    for ($number = 0; $number < 100; $number++) {
        toolReport($project, $receivedAt, [toolFinding('vendor/other', 'low')]);
    }

    $historyQueries = [];
    DB::listen(function ($query) use (&$historyQueries): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'health_reports')) {
            $historyQueries[] = $query->sql;
        }
    });

    $result = runTool(SearchFindingsTool::class, $user, ['from' => '2026-11-02', 'package' => 'needle']);

    expect(array_column($result['findings'], 'reportId'))->toBe([$match->public_id])
        ->and($result['isTruncated'])->toBeFalse()
        ->and($historyQueries)->toHaveCount(5)
        ->and(implode("\n", $historyQueries))->not->toContain('select *');

    $truncated = runTool(SearchFindingsTool::class, $user, ['from' => '2026-11-02']);

    expect($truncated['findings'])->toHaveCount(100)
        ->and($truncated['isTruncated'])->toBeTrue();
});

it('marks a finding search incomplete only when more than the project limit are visible', function (): void {
    $user = toolUser();

    foreach (range(1, AssistantQueryService::SEARCH_PROJECT_LIMIT) as $position) {
        Project::factory()->create(['name' => 'Project '.$position, 'slug' => 'project-'.$position]);
    }

    Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    $atLimit = runTool(SearchFindingsTool::class, $user);

    $lastProject = Project::factory()->create(['name' => 'Z Last Project', 'slug' => 'last-project']);
    toolReport($lastProject, '2026-11-02 08:00:00', [toolFinding('vendor/needle', 'low')]);

    $overLimit = runTool(SearchFindingsTool::class, $user);
    $narrowed = runTool(SearchFindingsTool::class, $user, ['project' => $lastProject->slug]);

    expect($atLimit)->toBe(['findings' => [], 'isTruncated' => false])
        ->and($overLimit)->toBe(['findings' => [], 'isTruncated' => true])
        ->and(array_column($narrowed['findings'], 'subject'))->toBe(['vendor/needle'])
        ->and($narrowed['isTruncated'])->toBeFalse();
});

it('marks a historical finding search incomplete when it reaches the report limit', function (): void {
    $project = Project::factory()->create(['slug' => 'report-heavy']);
    $user = toolUser();
    toolReport($project, '2026-11-02 08:00:00', [toolFinding('vendor/needle', 'low')]);

    for ($number = 0; $number < AssistantQueryService::SEARCH_REPORT_LIMIT; $number++) {
        toolReport($project, '2026-11-03 08:00:00', []);
    }

    $broad = runTool(SearchFindingsTool::class, $user, ['project' => 'report-heavy', 'from' => '2026-11-02', 'package' => 'needle']);
    $narrow = runTool(SearchFindingsTool::class, $user, ['project' => 'report-heavy', 'to' => '2026-11-02', 'package' => 'needle']);

    expect($broad['findings'])->toBeEmpty()
        ->and($broad['isTruncated'])->toBeTrue()
        ->and(array_column($narrow['findings'], 'subject'))->toBe(['vendor/needle'])
        ->and($narrow['isTruncated'])->toBeFalse();
});

it('returns the exception groups, the runtime summary and the schedule status of a project', function () {
    leakyProject();
    $user = toolUser();

    $exceptions = runTool(ListExceptionGroupsTool::class, $user, ['project' => 'shop', 'range' => '6h']);
    $resolvedOnly = runTool(ListExceptionGroupsTool::class, $user, ['project' => 'shop', 'status' => 'resolved']);
    $runtime = runTool(GetRuntimeSummaryTool::class, $user, ['project' => 'shop']);
    $schedule = runTool(GetScheduleStatusTool::class, $user, ['project' => 'shop', 'range' => '7d']);

    expect($exceptions['range'])->toBe('6h')
        ->and($exceptions['exceptionGroups'][0])->toMatchArray(['class' => 'RuntimeException', 'message' => 'Payment failed', 'status' => 'open', 'range_count' => 0, 'count' => 4])
        ->and($exceptions['exceptionGroups'][0])->not->toHaveKeys(['frames', 'previous', 'fix', 'assignee', 'fingerprint'])
        ->and($resolvedOnly['exceptionGroups'])->toBe([])
        ->and($runtime['runtime']['range'])->toBe('24h')
        ->and($runtime['runtime']['requests'])->not->toHaveKey('timeline')
        ->and($runtime['runtime']['requests']['routes'][0])->toMatchArray(['route' => 'checkout.store', 'method' => 'POST', 'count' => 10])
        ->and($runtime['runtime'])->not->toHaveKeys(['servers', 'deprecations', 'deploys'])
        // #439: outcomes is always a map, `{}` when empty.
        ->and((string) (new GetRuntimeSummaryTool($user))->handle(new Request(['project' => 'shop'])))->toContain('"outcomes":{}')->not->toContain('"outcomes":[]')
        ->and($schedule['scheduledTasks'][0])->toMatchArray(['task' => 'artisan reports:send', 'expression' => '0 3 * * *', 'runs' => ['finished' => 0, 'failed' => 0, 'skipped' => 0]])
        ->and(runTool(GetRuntimeSummaryTool::class, $user, ['project' => 'unknown']))->toHaveKey('error');

    Project::factory()->create(['slug' => 'quiet']);
    expect(runTool(GetRuntimeSummaryTool::class, $user, ['project' => 'quiet'])['runtime'])->toBeNull();
});

it('applies the exception status filter before the tool result limit', function () {
    ['project' => $project] = leakyProject();
    $attributes = $project->exceptionGroups()->sole()->getAttributes();
    unset($attributes['id']);
    $rows = [];

    foreach (range(1, 100) as $number) {
        $rows[] = [...$attributes, 'public_id' => (string) Str::uuid7(), 'fingerprint' => hash('sha256', "open-{$number}")];
    }

    DB::table('exception_groups')->insert($rows);
    $resolvedId = (string) Str::uuid7();
    DB::table('exception_groups')->insert([
        ...$attributes,
        'public_id' => $resolvedId,
        'fingerprint' => hash('sha256', 'resolved'),
        'status' => 'resolved',
    ]);

    $result = runTool(ListExceptionGroupsTool::class, toolUser(), ['project' => 'shop', 'status' => 'resolved']);

    expect(array_column($result['exceptionGroups'], 'id'))->toBe([$resolvedId]);
});

it('answers a missing project with an error the model can act on', function (string $tool) {
    // #435: these crashed with "An internal server error occurred." when project was missing.
    expect(runTool($tool, toolUser(), []))->toBe(['error' => 'The project field is required.']);
})->with([
    GetLatestReportTool::class, CompareReportsTool::class, GetReportHistoryTool::class, GetUpgradePlanTool::class,
    ListExceptionGroupsTool::class, GetRuntimeSummaryTool::class, GetScheduleStatusTool::class,
]);

it('refuses invalid filters instead of ignoring them', function (string $tool, array $arguments, string $error) {
    Project::factory()->create(['slug' => 'shop']);

    expect(runTool($tool, toolUser(), $arguments))->toBe(['error' => $error]);
})->with([
    'range' => [ListExceptionGroupsTool::class, ['project' => 'shop', 'range' => '10y'], 'The range must be one of: 1h, 6h, 24h, 7d, 14d.'],
    'runtime range' => [GetRuntimeSummaryTool::class, ['project' => 'shop', 'range' => '10y'], 'The range must be one of: 1h, 6h, 24h, 7d, 14d.'],
    'severity' => [SearchFindingsTool::class, ['minimum_severity' => 'bogus'], 'The minimum severity must be one of: critical, high, medium, low, info.'],
    'date' => [SearchFindingsTool::class, ['from' => 'garbage'], 'The from field must match the format Y-m-d.'],
    'package' => [SearchFindingsTool::class, ['package' => ['a']], 'The package field must be a string.'],
    'long package' => [SearchFindingsTool::class, ['package' => str_repeat('a', 256)], 'The package field must not be greater than 255 characters.'],
    'long project cursor' => [ListProjectsTool::class, ['after' => str_repeat('a', 256)], 'The after field must not be greater than 255 characters.'],
]);

it('treats a blank date as no date, so the search stays on the latest reports', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-01 08:00:00', [toolFinding('monolog/monolog', 'low')]);
    toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high')]);
    $user = toolUser();

    expect(runTool(SearchFindingsTool::class, $user, ['from' => '', 'to' => '']))->toBe(runTool(SearchFindingsTool::class, $user, []));
});

it('says why there is nothing to compare', function () {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-01 08:00:00', [toolFinding('monolog/monolog', 'low')]);
    $user = toolUser();

    expect(runTool(CompareReportsTool::class, $user, ['project' => 'shop']))->toBe(['error' => 'This project has no earlier report to compare with yet.'])
        ->and(runTool(CompareReportsTool::class, $user, ['project' => 'shop', 'to_report_id' => (string) Str::uuid7()]))->toBe(['error' => 'This project has no report with this id. Call GetReportHistory for the report ids.']);
});

it('gives nothing to a user without can-show-projects', function (string $tool) {
    $shop = Project::factory()->create(['slug' => 'shop']);
    toolReport($shop, '2026-11-02 08:00:00', [toolFinding('guzzlehttp/guzzle', 'high')]);

    expect(runTool($tool, User::factory()->create(), ['project' => 'shop']))
        ->toBe(['error' => 'The user lacks the can-show-projects permission.']);
})->with(ALL_ASSISTANT_TOOLS);

/**
 * A project with a push token, two reports, an exception group with stack frames (file paths)
 * assigned to a user, a request runtime row, a deprecation with its source file and a scheduled
 * task: everything a tool could leak.
 *
 * @return array{project: Project, token: string, assignee: User}
 */
function leakyProject(): array
{
    $shop = Project::factory()->create(['slug' => 'shop']);
    $token = app(RotateProjectTokenAction::class)->execute($shop);
    toolReport($shop, now()->subDay()->toDateTimeString(), [toolFinding('monolog/monolog', 'low')]);
    toolReport($shop, now()->toDateTimeString(), [toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1')]);
    $assignee = User::factory()->create(['email' => 'assignee@example.test', 'first_name' => 'Assigned', 'last_name' => 'Person']);

    ExceptionGroup::query()->create([
        'project_id' => $shop->id, 'fingerprint' => str_repeat('a', 64), 'environment' => 'production', 'class' => 'RuntimeException',
        'message' => 'Payment failed', 'frames' => [['file' => 'app/Actions/SecretPathAction.php', 'line' => 12, 'function' => 'pay', 'inApp' => true]],
        'previous' => [], 'context_kind' => 'request', 'context_name' => 'checkout.store', 'count' => 4,
        'first_seen_at' => now()->subHour(), 'last_seen_at' => now(), 'status' => 'open',
    ])->forceFill(['assigned_user_id' => $assignee->id])->save();

    foreach ([['request', ['route' => 'checkout.store', 'method' => 'POST', 'statusClass' => '2xx']], ['deprecation', ['source' => 'vendor/acme/secret-path/src/Legacy.php', 'message' => 'Legacy call', 'phpVersion' => '8.4']], ['server', ['server' => 'web-secret-host']]] as $position => [$type, $dimensions]) {
        RuntimeAggregate::query()->create([
            'project_id' => $shop->id, 'type' => $type, 'bucket' => now()->subMinutes(5)->startOfMinute(), 'sample_rate' => 1,
            'dimension_key' => str_repeat((string) $position, 64), 'dimensions' => $dimensions, 'count' => 10, 'error_count' => 1, 'total_ms' => 500, 'max_ms' => 90,
        ]);
    }

    ScheduledTask::query()->create([
        'project_id' => $shop->id, 'task_id' => hash('sha256', 'artisan reports:send'), 'task' => 'artisan reports:send',
        'expression' => '0 3 * * *', 'timezone' => 'UTC', 'environments' => ['production'], 'position' => 0,
    ]);

    return ['project' => $shop, 'token' => $token, 'assignee' => $assignee];
}

/**
 * What a tool output may never contain.
 */
function expectNoLeaks(string $output, Project $project, string $token, User $assignee, ?string $apiKey = null): void
{
    expect($output)->not->toContain($token)
        ->and($output)->not->toContain((string) $project->fresh()->push_token_hash)
        ->and($output)->not->toContain('push_token')
        ->and($output)->not->toContain('assignee@example.test')
        ->and($output)->not->toContain('Assigned Person')
        ->and($output)->not->toContain('reader@example.test')
        ->and($output)->not->toContain(base_path())
        ->and($output)->not->toContain('"path"')
        ->and($output)->not->toContain('SecretPathAction')
        ->and($output)->not->toContain('secret-path')
        ->and($output)->not->toContain('web-secret-host');

    if ($apiKey !== null) {
        expect($output)->not->toContain($apiKey)
            ->and($output)->not->toContain(hash('sha256', $apiKey));
    }
}

it('never puts tokens, user data or file paths in what the tools return', function () {
    ['project' => $shop, 'token' => $token, 'assignee' => $assignee] = leakyProject();
    $user = toolUser();
    $user->forceFill(['email' => 'reader@example.test'])->save();

    $output = collect(ALL_ASSISTANT_TOOLS)
        ->map(fn (string $tool): string => (string) (new $tool($user))->handle(new Request(['project' => 'shop'])))
        ->implode("\n");

    // The tools did read the data: the leak checks below are not vacuous.
    expect($output)->toContain('Payment failed')
        ->and($output)->toContain('checkout.store')
        ->and($output)->toContain('artisan reports:send');

    expectNoLeaks($output, $shop, $token, $assignee);
});

it('never puts tokens, API keys, user data or file paths in what the MCP tools return', function () {
    config(['excubia.mcp_enabled' => true]);
    ['project' => $shop, 'token' => $token, 'assignee' => $assignee] = leakyProject();
    $user = toolUser();
    $user->forceFill(['email' => 'reader@example.test'])->save();
    $apiKey = app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Claude Code', [
        ApiKeyScopeEnum::ProjectsRead, ApiKeyScopeEnum::ReportsRead, ApiKeyScopeEnum::ExceptionsRead,
        ApiKeyScopeEnum::FindingsRead, ApiKeyScopeEnum::RuntimeRead,
    ], null));
    $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Authorization' => 'Bearer '.$apiKey];
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass, 'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-pest', 'version' => '1.0.0']];

    $outputs = [(string) $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta]], [...$headers, 'Mcp-Method' => 'tools/list'])->assertOk()->getContent()];

    // list-alert-mutes needs a write scope this reader cannot have: AiWriteToolsTest covers what it returns.
    foreach (array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Read), ['list-alert-mutes']) as $name) {
        $outputs[] = (string) $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => ['project' => 'shop'], '_meta' => $meta]], [...$headers, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => $name])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->getContent();
    }

    $output = implode("\n", $outputs);

    expect($output)->toContain('Payment failed')->and($output)->toContain('artisan reports:send');
    expectNoLeaks($output, $shop, $token, $assignee, $apiKey);
});

/**
 * One successful call of every write tool (#320) on the leaky project, with the arguments a model
 * would send: the assignee is given by email, so a leak of it would show.
 *
 * @return array<string, array<string, mixed>>
 */
function writeToolCalls(Project $shop): array
{
    $finding = $shop->findings()->firstOrCreate(['fingerprint' => str_repeat('f', 64)], [
        'check_id' => 'composer-audit', 'severity' => 'high', 'status' => 'open',
        'finding' => toolFinding('guzzlehttp/guzzle', 'high', 'GHSA-1'), 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    AlertLog::query()->create(['uuid' => (string) Str::uuid(), 'project_id' => $shop->id, 'event' => 'finding.new', 'severity' => 'high', 'subject' => 'app/Secret/SecretPathAction.php', 'summary' => 'New finding', 'status' => AlertLog::SENT, 'deliveries' => []]);
    $groupId = ExceptionGroup::query()->where('project_id', $shop->id)->value('public_id');
    $windowId = MaintenanceWindow::query()->create(['project_id' => $shop->id, 'name' => 'Deploy', 'recurrence' => MaintenanceWindow::WEEKLY, 'timezone' => 'UTC', 'weekdays' => [1], 'start_time' => '02:00', 'duration_minutes' => 30])->public_id;

    return [
        'update-exception-status' => ['project' => 'shop', 'ids' => [$groupId], 'status' => 'resolved'],
        'assign-items' => ['project' => 'shop', 'exception_group_ids' => [$groupId], 'assignee' => 'assignee@example.test'],
        'dismiss-finding' => ['project' => 'shop', 'fingerprint' => $finding->fingerprint, 'kind' => 'accepted_risk', 'reason' => 'Not used in production', 'until' => now()->addWeek()->toDateString()],
        'restore-finding' => ['project' => 'shop', 'fingerprint' => $finding->fingerprint],
        'mute-alert' => ['project' => 'shop', 'target' => 'rule', 'event' => 'finding.new', 'duration' => '24h'],
        'unmute-alert' => ['project' => 'shop', 'target' => 'maintenance_window', 'maintenance_window_id' => $windowId],
        'refresh-report' => ['project' => 'excubia'],
    ];
}

it('never puts tokens, API keys, user data or file paths in what the write tools return, in the assistant and over MCP', function () {
    config(['excubia.mcp_enabled' => true]);
    app(SettingsRepositoryService::class)->save(['ai_disabled_tools' => []]);
    Queue::fake();
    ['project' => $shop, 'token' => $token, 'assignee' => $assignee] = leakyProject();
    assignTestRole($assignee, RoleEnum::Reader->value);
    Project::factory()->create(['slug' => 'excubia', 'is_system' => true]);
    $admin = toolUser(RoleEnum::Admin);
    $admin->forceFill(['email' => 'reader@example.test'])->save();
    $apiKey = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Claude Code', [
        ApiKeyScopeEnum::ReportsWrite, ApiKeyScopeEnum::ExceptionsWrite, ApiKeyScopeEnum::FindingsWrite,
        ApiKeyScopeEnum::AlertsWrite, ApiKeyScopeEnum::MaintenanceWindowsWrite,
    ], null));
    $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Authorization' => 'Bearer '.$apiKey];
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass, 'io.modelcontextprotocol/clientInfo' => ['name' => 'excubia-pest', 'version' => '1.0.0']];
    $outputs = [];

    foreach (writeToolCalls($shop) as $name => $arguments) {
        $class = ExcubiaAssistantAgent::TOOLS[$name];
        $outputs[] = $assistantOutput = (string) (new $class($admin))->handle(new Request($arguments));
        expect(json_decode($assistantOutput, true))->not->toHaveKey('error');
    }

    // The same calls again over MCP: the mute, window and finding exist again first.
    foreach (writeToolCalls($shop) as $name => $arguments) {
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments, '_meta' => $meta]], [...$headers, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => $name])->assertOk();
        expect($response->json('result.isError'))->toBeFalse($name.' '.(string) $response->getContent());
        $outputs[] = (string) $response->getContent();
    }

    expectNoLeaks(implode("\n", $outputs), $shop, $token, $assignee, $apiKey);
});

it('gives the agent the read tools and default write tools of the user who asks', function () {
    $tools = collect((new ExcubiaAssistantAgent(toolUser()))->tools())->map(fn (object $tool): string => $tool::class)->all();
    $writeTools = array_diff(ExcubiaAssistantAgent::toolNames(AiToolKindEnum::Write), ['unmute-alert']);

    expect(array_slice($tools, 0, 10))->toBe(ALL_ASSISTANT_TOOLS)
        ->and(array_slice($tools, 10))->toBe(array_values(array_intersect_key(ExcubiaAssistantAgent::TOOLS, array_flip($writeTools))));
});
