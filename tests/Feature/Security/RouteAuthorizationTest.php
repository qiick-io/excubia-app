<?php

declare(strict_types=1);

use App\Actions\AssignProjectItemAction;
use App\Actions\RotateProjectTokenAction;
use App\Actions\StorePushedReportAction;
use App\Actions\UpdateExceptionStatusAction;
use App\Enums\ExceptionStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\FleetController;
use App\Http\Controllers\ProjectReportController;
use App\Jobs\DeliverAlertJob;
use App\Models\Activity;
use App\Models\AlertLog;
use App\Models\AlertMute;
use App\Models\ApiKey;
use App\Models\ExceptionGroup;
use App\Models\Finding;
use App\Models\MaintenanceWindow;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Models\Conversation;

/**
 * Security review (#51): walks every named route of the app as a low-privilege user and as a
 * non-admin user holding every permission, against a project restricted to admins and its
 * children. Nothing about that project may be read or changed, and a reader may change nothing.
 */
const HIDDEN_PROJECT_NAME = 'Classified Vault';

const HIDDEN_PROJECT_SLUG = 'classified-vault';

/**
 * Account routes every signed-in user may call on their own account; a reader changing its own
 * profile or marking its own notifications read is not a finding.
 */
const SELF_SERVICE_ROUTES = ['profile.update', 'profile.destroy', 'locale.update', 'user-password.update', 'profile.alerts.update', 'profile.alerts.test', 'notifications.read', 'notifications.unread', 'api-keys.store', 'browser-sessions.destroy', 'identity-confirmation.result'];

beforeEach(function () {
    $this->withoutVite();
    Http::preventStrayRequests();
    Queue::fake();
    $this->seed(PermissionSeeder::class);
    Date::setTestNow('2026-11-05 12:00:00');
    app(SettingsRepositoryService::class)->setMany(['ai_enabled' => true]);

    $this->admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $this->hidden = Project::factory()->create(['name' => HIDDEN_PROJECT_NAME, 'slug' => HIDDEN_PROJECT_SLUG, 'visibility' => ProjectVisibilityEnum::Admins]);
    $this->visible = Project::factory()->create(['name' => 'Public Shop', 'slug' => 'public-shop']);
    app(RotateProjectTokenAction::class)->execute($this->hidden);

    app(StorePushedReportAction::class)->execute($this->hidden, (string) Str::uuid(), Date::now(), [
        'schemaVersion' => 1,
        'checks' => [[
            'checkId' => 'composer-audit', 'name' => 'Composer audit', 'status' => 'fail',
            'findings' => [[
                'checkId' => 'composer-audit', 'severity' => 'critical', 'status' => 'fail', 'subject' => 'vault/secret-package',
                'message' => 'Known vulnerability', 'fixHint' => '', 'evidenceUrl' => null,
            ]],
        ]],
        'upgradePlan' => [],
    ]);

    $this->children = [
        'finding' => Finding::query()->where('project_id', $this->hidden->id)->firstOrFail(),
        'exceptionGroup' => ExceptionGroup::query()->create([
            'project_id' => $this->hidden->id, 'fingerprint' => str_repeat('a', 64), 'environment' => 'production', 'class' => 'RuntimeException',
            'message' => 'vault failure', 'frames' => [], 'previous' => [], 'context_kind' => 'request', 'context_name' => 'vault.open',
            'count' => 1, 'first_seen_at' => Date::now(), 'last_seen_at' => Date::now(), 'status' => 'open',
        ]),
        'alertMute' => AlertMute::query()->create(['project_id' => $this->hidden->id, 'event' => 'project.stale']),
        'maintenanceWindow' => MaintenanceWindow::query()->create([
            'project_id' => $this->hidden->id, 'name' => 'Vault night', 'recurrence' => 'weekly', 'weekdays' => [2],
            'start_time' => '02:00', 'duration_minutes' => 60, 'timezone' => 'UTC',
        ]),
    ];
    $this->alert = AlertLog::query()->where('project_id', $this->hidden->id)->first();

    $this->conversation = Conversation::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'participant_type' => Conversation::participantType($this->admin),
        'participant_id' => Conversation::participantKey($this->admin),
        'title' => 'Admin chat about '.HIDDEN_PROJECT_NAME,
    ]);
    $this->group = UserGroup::query()->create(['name' => 'Ops']);
    $this->projectGroup = ProjectGroup::query()->create(['name' => 'Vault clients']);
    $this->projectGroup->projects()->attach($this->hidden->id);
    $this->customRole = Role::query()->create(['name' => 'auditor', 'guard_name' => 'web']);
    $this->adminApiKey = ApiKey::factory()->for($this->admin, 'owner')->create(['created_by' => $this->admin->id]);
});

/**
 * Every named route the app itself defines (not Fortify, Passkeys or Inertia DevTools), one
 * entry per method and, for `{view}` routes, per tab.
 *
 * @return list<array{name: string, method: string, view: string|null, route: Route}>
 */
function appRoutes(): array
{
    $entries = [];

    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $name = $route->getName();
        $action = $route->getActionName();

        if ($name === null || str_starts_with($route->uri(), 'api/') || str_starts_with($name, 'setup.') || str_starts_with($name, 'storage.')
            || ! (str_starts_with($action, 'App\\') || $action === 'Closure')) {
            continue;
        }

        $views = match ($name) {
            'projects.view' => ProjectReportController::VIEWS,
            'fleet.view' => FleetController::VIEWS,
            default => [null],
        };

        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS', 'QUERY']) as $method) {
            foreach ($views as $view) {
                $entries[] = ['name' => $name, 'method' => $method, 'view' => $view, 'route' => $route];
            }
        }
    }

    return $entries;
}

/**
 * The URL of a route with every parameter pointing at the hidden project, its children, or
 * records of other users.
 */
function hiddenTargetUrl(array $entry, Project $routeProject): string
{
    /** @var Route $route */
    $route = $entry['route'];
    $test = test();
    $values = [
        'project' => $route->bindingFieldFor('project') === 'slug' ? $routeProject->slug : $routeProject->id,
        'view' => $entry['view'],
        'finding' => $test->children['finding']->id,
        'exceptionGroup' => $test->children['exceptionGroup']->id,
        'alertMute' => $test->children['alertMute']->id,
        'maintenanceWindow' => $test->children['maintenanceWindow']->id,
        'user' => $test->admin->id,
        'group' => $test->group->id,
        'project_group' => $test->projectGroup->id,
        'projectGroup' => $test->projectGroup->public_id,
        'role' => $test->customRole->id,
        'conversation' => $test->conversation->id,
        'apiKey' => $test->adminApiKey->id,
        'grantId' => $test->adminApiKey->public_id,
        'uuid' => (string) Str::uuid(),
        'publicId' => (string) Str::uuid(),
        'asset' => 'logo',
        'channel' => 'webhook',
        'list' => str_starts_with($entry['name'], 'system.') ? 'pushes' : 'mutes',
    ];
    $parameters = [];

    foreach ($route->parameterNames() as $parameter) {
        expect(array_key_exists($parameter, $values))->toBeTrue("No test value for route parameter {$parameter} of {$entry['name']}");
        $parameters[$parameter] = $values[$parameter];
    }

    return route($entry['name'], $parameters);
}

/**
 * A body that passes validation where it can, so a missing authorization check shows up as a
 * success instead of hiding behind a validation error.
 *
 * @return array<string, mixed>
 */
function plausibleBody(?AlertLog $alert): array
{
    return [
        'name' => 'Renamed', 'slug' => 'renamed', 'is_enabled' => true, 'visibility' => 'everyone',
        'status' => 'ignored', 'is_dismissed' => true, 'kind' => 'accepted_risk', 'reason' => 'Accepted risk',
        'alert_id' => $alert?->id, 'scope' => 'rule', 'duration' => '1h',
        'recurrence' => 'weekly', 'timezone' => 'UTC', 'weekdays' => [1], 'start_time' => '02:00', 'duration_minutes' => 30,
        'message' => 'hello', 'ids' => [], 'permissions' => [], 'roles' => ['reader'], 'users' => [],
        'first_name' => 'Eve', 'email' => 'eve@example.com', 'password' => 'Password-123456!', 'password_confirmation' => 'Password-123456!',
    ];
}

it('walks every named route as a reader without reading the hidden project or changing anything', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $failures = [];

    foreach (appRoutes() as $entry) {
        if ($entry['method'] !== 'GET' && in_array($entry['name'], SELF_SERVICE_ROUTES, true)) {
            continue;
        }

        $url = hiddenTargetUrl($entry, $this->hidden);
        $response = $this->actingAs($reader)->call($entry['method'], $url, $entry['method'] === 'GET' ? [] : plausibleBody($this->alert));
        $status = $response->getStatusCode();
        // The error page's top-level Inertia `url` echoes the path the reader typed (#423). On that
        // page only, remove exactly that one value; the slug or name anywhere else (props, title,
        // links) still fails below.
        $content = (string) $response->getContent();

        if (str_contains($content, '"component":"errors\\/error-page"')) {
            $echoedUrl = '"url":'.json_encode(parse_url($url, PHP_URL_PATH)).',"version":';
            $content = preg_replace('/'.preg_quote($echoedUrl, '/').'/', '"url":"","version":', $content, 1);
        }
        $label = "{$entry['method']} {$entry['name']} ({$url}) → {$status}";

        $refusals = match ($entry['name']) {
            'mcp' => [401],
            'passport.authorizations.unsupported-method', 'passport.authorizations.effective-access-unsupported-method' => [405],
            default => [403, 404],
        };

        if ($entry['method'] !== 'GET' && ! in_array($status, $refusals, true)) {
            $failures[] = $label.' (a reader changed something)';
        }

        if (str_contains($content, HIDDEN_PROJECT_NAME) || str_contains($content, HIDDEN_PROJECT_SLUG)) {
            $failures[] = $label.' (the hidden project leaked)';
        }

        if ($status >= 500) {
            $failures[] = $label.' (server error)';
        }
    }

    expect($failures)->toBe([])
        ->and($this->hidden->fresh()->name)->toBe(HIDDEN_PROJECT_NAME)
        ->and($this->children['finding']->fresh()->dismissed_at)->toBeNull()
        ->and($this->children['exceptionGroup']->fresh()->status->value)->toBe('open')
        ->and(AlertMute::query()->whereKey($this->children['alertMute']->id)->exists())->toBeTrue()
        ->and(MaintenanceWindow::query()->whereKey($this->children['maintenanceWindow']->id)->exists())->toBeTrue()
        ->and($this->adminApiKey->fresh()->revoked_at)->toBeNull();
});

it('answers a hidden project like a slug that does not exist', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $hidden = $this->actingAs($reader)->get(route('projects.show', HIDDEN_PROJECT_SLUG));
    $missing = $this->actingAs($reader)->get(route('projects.show', 'no-such-project'));

    // Same status and the same page: a 403 would tell the reader the hidden project exists (#423).
    expect($hidden->getStatusCode())->toBe(404)->toBe($missing->getStatusCode());
    $hidden->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->where('status', 404));
    $missing->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->where('status', 404));
});

it('keeps the hidden project and its children out of reach of a non-admin holding every permission', function () {
    $role = Role::query()->create(['name' => 'operator', 'guard_name' => 'web']);
    $role->syncPermissions(PermissionEnum::values());
    $operator = assignTestRole(User::factory()->create(), 'operator');
    $failures = [];

    foreach (appRoutes() as $entry) {
        $parameters = $entry['route']->parameterNames();
        $touchesProject = array_intersect($parameters, ['project', 'finding', 'exceptionGroup', 'alertMute', 'maintenanceWindow', 'conversation']) !== [];

        if (! $touchesProject) {
            continue;
        }

        // The hidden project itself, and its children under a project the operator may edit.
        foreach (array_unique([$this->hidden->id, in_array('project', $parameters, true) && array_intersect($parameters, ['finding', 'exceptionGroup', 'alertMute', 'maintenanceWindow']) !== [] ? $this->visible->id : $this->hidden->id]) as $projectId) {
            $routeProject = Project::query()->findOrFail($projectId);
            $url = hiddenTargetUrl($entry, $routeProject);
            $response = $this->actingAs($operator)->call($entry['method'], $url, $entry['method'] === 'GET' ? [] : plausibleBody($this->alert));
            $status = $response->getStatusCode();
            $isRejected = in_array($status, [403, 404], true)
                // A child of another project fails validation (exists rule scoped to the project).
                || ($status === 302 && session()->has('errors'));

            if (! $isRejected) {
                $failures[] = "{$entry['method']} {$entry['name']} ({$url}) → {$status}";
            }

            session()->forget('errors');
        }
    }

    expect($failures)->toBe([])
        ->and($this->hidden->fresh()->name)->toBe(HIDDEN_PROJECT_NAME)
        ->and($this->hidden->fresh()->push_token_hash)->not->toBeNull()
        ->and($this->children['finding']->fresh()->dismissed_at)->toBeNull()
        ->and($this->children['exceptionGroup']->fresh()->status->value)->toBe('open');
});

it('keeps the hidden project off the install-wide pages for a non-admin holding every permission', function () {
    // Something about both projects on each install-wide page: pushes, skipped runtime types,
    // a failed alert delivery, activity log entries (created, token rotated) and a failed job.
    foreach ([$this->hidden, $this->visible] as $project) {
        $project->forceFill(['skipped_runtime_aggregates' => 3])->save();
        AlertLog::query()->forceCreate([
            'uuid' => (string) Str::uuid(), 'project_id' => $project->id, 'event' => 'project.stale', 'severity' => 'warning',
            'summary' => $project->name.' is stale', 'status' => AlertLog::FAILED, 'deliveries' => ['webhook' => AlertLog::FAILED],
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => DeliverAlertJob::class, 'data' => ['command' => serialize(new DeliverAlertJob('webhook', ['project' => ['name' => $project->name, 'slug' => $project->slug]]))]]),
            'exception' => 'RuntimeException: Alert delivery to webhook failed: HTTP 500', 'failed_at' => Date::now(),
        ]);
    }

    $role = Role::query()->create(['name' => 'operator', 'guard_name' => 'web']);
    $role->syncPermissions(PermissionEnum::values());
    $operator = assignTestRole(User::factory()->create(), 'operator');

    foreach (['system.index', 'activity-logs.index', 'jobs.index'] as $name) {
        $content = (string) $this->actingAs($operator)->get(route($name))->assertOk()->getContent();

        expect(str_contains($content, HIDDEN_PROJECT_NAME) || str_contains($content, HIDDEN_PROJECT_SLUG))->toBeFalse("{$name} leaked the hidden project");
    }

    // The pages still list the visible project to the operator, and everything to an admin.
    expect((string) $this->actingAs($operator)->get(route('system.index'))->getContent())->toContain('Public Shop')
        ->and((string) $this->actingAs($operator)->get(route('activity-logs.index'))->getContent())->toContain('Public Shop')
        ->and((string) $this->actingAs($this->admin)->get(route('system.index'))->getContent())->toContain(HIDDEN_PROJECT_NAME)
        ->and((string) $this->actingAs($this->admin)->get(route('activity-logs.index'))->getContent())->toContain(HIDDEN_PROJECT_NAME);
});

it('does not let a user continue or read another user\'s assistant conversation', function () {
    $role = Role::query()->create(['name' => 'ai-user', 'guard_name' => 'web']);
    $role->syncPermissions([PermissionEnum::CanUseAi->value, PermissionEnum::CanShowProjects->value]);
    $user = assignTestRole(User::factory()->create(), 'ai-user');

    $this->actingAs($user)->get(route('ai.show', $this->conversation->id))->assertNotFound();
    $this->actingAs($user)->postJson(route('ai.store'), ['message' => 'hi', 'conversation_id' => $this->conversation->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('conversation_id');
    $this->actingAs($user)->delete(route('ai.conversations.destroy'), ['ids' => [$this->conversation->id]]);

    expect(Conversation::query()->whereKey($this->conversation->id)->exists())->toBeTrue();
});

it('keeps audit entries for restricted child records within the project perimeter', function () {
    $activityRole = Role::query()->create(['name' => 'project-auditor']);
    $activityRole->givePermissionTo(['can-show-projects', 'can-show-activity-logs']);
    $viewer = assignTestRole(User::factory()->create(), $activityRole->name);

    foreach (['finding', 'exceptionGroup'] as $subject) {
        activity()->causedBy($viewer)->performedOn($this->children[$subject])->event('assigned')->log('Restricted assignment');
    }
    $visibleException = $this->children['exceptionGroup']->replicate(['public_id']);
    $visibleException->project_id = $this->visible->id;
    $visibleException->save();
    activity()->causedBy($viewer)->performedOn($visibleException)->event('assigned')->log('Visible assignment');

    $this->actingAs($viewer)->get(route('activity-logs.index', ['event' => 'assigned']))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('activityLogs.data', 1)->where('activityLogs.data.0.description', 'Visible assignment'));
});

it('keeps new activity about pruned items within the original project perimeter', function () {
    $activityRole = Role::query()->create(['name' => 'project-auditor']);
    $activityRole->givePermissionTo([PermissionEnum::CanShowProjects->value, PermissionEnum::CanShowActivityLogs->value]);
    $viewer = assignTestRole(User::factory()->create(), $activityRole->name);

    $visibleEntries = [];
    foreach ([$this->children['finding'], $this->children['exceptionGroup']] as $hiddenItem) {
        $visibleItem = $hiddenItem->replicate(['public_id']);
        $visibleItem->project_id = $this->visible->id;
        $visibleItem->save();

        foreach ([$hiddenItem, $visibleItem] as $item) {
            app(AssignProjectItemAction::class)->execute($item, $this->admin, $this->admin);

            if ($item instanceof ExceptionGroup) {
                app(UpdateExceptionStatusAction::class)->execute($item, ExceptionStatusEnum::Resolved, $this->admin);
            }

            if ($item === $visibleItem) {
                array_push($visibleEntries, ...Activity::query()
                    ->where('subject_type', $item->getMorphClass())
                    ->where('subject_id', (string) $item->id)
                    ->whereIn('event', ['assigned', 'status_changed'])
                    ->pluck('public_id')->all());
            }

            $item->delete();
        }
    }

    expect($visibleEntries)->toHaveCount(3);
    $response = $this->actingAs($viewer)->get(route('activity-logs.index'))->assertOk();
    $entries = collect($response->viewData('page')['props']['activityLogs']['data'])
        ->whereIn('event', ['assigned', 'status_changed'])->pluck('public_id')->all();

    expect($entries)->toEqualCanonicalizing($visibleEntries);
});
