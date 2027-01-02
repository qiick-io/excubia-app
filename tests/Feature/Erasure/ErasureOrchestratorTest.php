<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\PinProjectAction;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\AlertEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum;
use App\Jobs\DeliverAlertJob;
use App\Models\AlertLog;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AlertNotification;
use App\Services\AlertDispatcherService;
use App\Services\ApiKeyErasureRepositoryService;
use App\Services\ApiKeyRepositoryService;
use App\Services\ErasureOrchestratorService;
use App\Services\ReportAlertsService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\HttpBasics\Erasure\HttpBasicsEraser;
use Qiick\HttpBasics\Events\SubjectErasedEvent;
use Spatie\Activitylog\Models\Activity;

/*
 * The resumable user erasure (#381): one request per case, every step from the encrypted
 * snapshot, a failed step resumed by excubia:resume-erasures, the case closed without the person.
 */

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
});

/**
 * Makes every statement on `user_identities` fail while the flag is set, on any engine (no DDL,
 * which would end the test's transaction on MySQL).
 */
function failUserIdentitiesWhile(ArrayObject $flag): void
{
    DB::connection()->beforeExecuting(function (string $query) use ($flag): void {
        if ($flag['down'] && str_contains($query, 'user_identities')) {
            throw new RuntimeException('user_identities unavailable');
        }
    });
}

function erasableUser(): User
{
    $user = User::factory()->create(['email' => 'erase-me@example.test', 'username' => 'erase-me', 'first_name' => 'Erasmus', 'last_name' => 'Gone']);
    app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Erasmus laptop', [ApiKeyScopeEnum::ProjectsRead], null));

    return $user;
}

it('erases a user in every step and closes the case without the person', function () {
    $user = erasableUser();
    app(GenerateNewRecoveryCodes::class)($user);
    $this->assertDatabaseHas('user_recovery_code_generations', ['user_id' => $user->id]);
    $apiKey = ApiKey::query()->sole();
    $originalKeyUuid = $apiKey->public_id;

    app(PinProjectAction::class)->execute($user, Project::factory()->create());

    app(DeleteUserAction::class)->execute($user);

    $this->assertDatabaseMissing('user_project_pins', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('user_recovery_code_generations', ['user_id' => $user->id]);
    $erasureRequest = ErasureRequest::query()->sole();
    $apiKey->refresh();

    expect($erasureRequest->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($erasureRequest->getRawOriginal('subject'))->toBeNull()
        ->and($erasureRequest->user_id)->toBeNull()
        ->and(collect($erasureRequest->steps)->pluck('status')->unique()->all())->toBe(['done'])
        ->and($apiKey->isRevoked())->toBeTrue()
        ->and($apiKey->public_id)->not->toBe($originalKeyUuid)
        ->and($apiKey->name)->toBe('[erased]')
        ->and(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();

    $audit = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();
    expect($audit->properties['erasure_request_id'])->toBe($erasureRequest->id)
        ->and(json_encode($audit->properties))->not->toContain('erase-me');
});

it('runs the qiick/laravel-audit eraser as its own step', function () {
    $user = erasableUser();
    $this->actingAs($user);
    $project = Project::factory()->create(['name' => 'Shop']);
    $causedIds = Activity::query()->where('causer_type', $user->getMorphClass())->where('causer_id', $user->id)->pluck('id');

    app(DeleteUserAction::class)->execute($user);

    expect(array_keys(ErasureRequest::query()->sole()->steps))->toContain('audit')
        ->and(ErasureRequest::query()->sole()->steps['audit']['status'])->toBe('done')
        ->and($causedIds)->not->toBeEmpty()
        ->and(Activity::query()->whereKey($causedIds)->whereNull('anonymised_at')->count())->toBe(0)
        ->and(json_encode(Activity::query()->where('subject_id', $project->id)->where('subject_type', $project->getMorphClass())->value('attribute_changes')))->toContain('Shop');
});

it('runs the qiick/laravel-settings eraser as its own step', function () {
    $user = erasableUser();

    app(DeleteUserAction::class)->execute($user);

    expect(array_keys(ErasureRequest::query()->sole()->steps))->toContain('settings')
        ->and(ErasureRequest::query()->sole()->steps['settings']['status'])->toBe('done');
});

it('keeps the project name when the person only acted through their API key on another subject', function () {
    $user = erasableUser();
    $apiKey = ApiKey::query()->sole();
    $otherCauser = User::factory()->create();
    $project = Project::factory()->create(['name' => 'Shop']);

    Activity::query()->create([
        'public_id' => (string) Str::uuid7(),
        'log_name' => 'default',
        'description' => 'Project updated',
        'event' => 'updated',
        'subject_type' => $project->getMorphClass(),
        'subject_id' => (string) $project->id,
        'causer_type' => $otherCauser->getMorphClass(),
        'causer_id' => (string) $otherCauser->id,
        'properties' => [
            'api_key_id' => $apiKey->public_id,
            'ip' => '203.0.113.9',
        ],
        'attribute_changes' => [
            'attributes' => ['name' => 'Shop'],
            'old' => ['name' => 'Store'],
        ],
    ]);

    app(DeleteUserAction::class)->execute($user);

    $credentialLinked = Activity::query()->where('description', 'Project updated')->sole();
    $attributeChanges = json_encode($credentialLinked->attribute_changes);

    expect($credentialLinked->anonymised_at)->not->toBeNull()
        ->and($attributeChanges)->toContain('Shop')
        ->and($attributeChanges)->toContain('Store')
        ->and($attributeChanges)->not->toContain('"name":"erased"')
        ->and(json_encode($credentialLinked->properties))->not->toContain('203.0.113.9');
});

it('leaves a failed step for excubia:resume-erasures, which finishes the case', function () {
    $user = erasableUser();
    $otherUser = User::factory()->create();
    $activityAt = now('UTC');
    $session = [
        'public_id' => (string) Str::uuid7(),
        'user_id' => $user->id,
        'ip_address' => '2001:db8::1',
        'user_agent_summary' => 'Firefox on Linux',
        'authenticated_at' => $activityAt,
        'last_activity_at' => $activityAt,
        'expires_at' => $activityAt->copy()->addDay(),
        'revoked_at' => null,
    ];
    $otherSession = array_replace($session, ['public_id' => (string) Str::uuid7(), 'user_id' => $otherUser->id]);
    DB::table('browser_sessions')->insert([
        $session,
        array_replace($session, ['public_id' => (string) Str::uuid7(), 'revoked_at' => $activityAt]),
        $otherSession,
    ]);

    // The OIDC eraser's table refuses every statement: its step fails; the next run succeeds.
    $isOidcStoreDown = new ArrayObject(['down' => true]);
    failUserIdentitiesWhile($isOidcStoreDown);

    app(DeleteUserAction::class)->execute($user);
    $erasureRequest = ErasureRequest::query()->sole();

    // Locked out at once, even though the erasure stopped.
    expect($erasureRequest->status)->toBe(ErasureRequest::STATUS_FAILED)
        ->and($erasureRequest->last_error_code)->toBe('step_failed:oidc')
        ->and($erasureRequest->steps['api-keys']['status'])->toBe('done')
        ->and($user->fresh()->is_active)->toBeFalse()
        ->and($user->fresh()->email)->toBe('erase-me@example.test');
    $this->assertDatabaseMissing('browser_sessions', ['user_id' => $user->id]);
    $this->assertDatabaseHas('browser_sessions', ['public_id' => $otherSession['public_id'], 'ip_address' => '2001:db8::1']);

    $isOidcStoreDown['down'] = false;

    $this->artisan('excubia:resume-erasures', ['--dry-run' => true])->expectsOutputToContain('Would resume 1 erasures')->assertSuccessful();
    expect($erasureRequest->fresh()->status)->toBe(ErasureRequest::STATUS_FAILED);

    $this->artisan('excubia:resume-erasures')->assertSuccessful();

    expect($erasureRequest->fresh()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and(User::withTrashed()->findOrFail($user->id)->email)->not->toBe('erase-me@example.test');
});

it('marks a snapshot that no longer decrypts and never retries it', function () {
    $user = erasableUser();
    $isOidcStoreDown = new ArrayObject(['down' => true]);
    failUserIdentitiesWhile($isOidcStoreDown);
    app(DeleteUserAction::class)->execute($user);
    $isOidcStoreDown['down'] = false;
    $erasureRequest = ErasureRequest::query()->sole();
    DB::table('erasure_requests')->where('id', $erasureRequest->id)->update(['subject' => 'not-encrypted']);

    $this->artisan('excubia:resume-erasures')->assertFailed();
    expect($erasureRequest->fresh()->last_error_code)->toBe(ErasureRequest::ERROR_SNAPSHOT_UNREADABLE);

    // Not retried, but listed for an admin on every run.
    $this->artisan('excubia:resume-erasures')
        ->expectsOutputToContain('Resumed 0 erasures')
        ->expectsOutputToContain('needs an admin')
        ->assertFailed();
});

it('keeps one open case per user', function () {
    $user = assignTestRole(erasableUser(), RoleEnum::Reader->value);
    $permissions = app(EffectivePermissionResolver::class);
    expect($permissions->permissionsFor($user))->not->toBeEmpty();

    $first = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));
    $second = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));

    expect($second->id)->toBe($first->id)
        ->and(ErasureRequest::query()->count())->toBe(1)
        ->and($permissions->permissionsFor($user))->toBe([]);
});

it('replaces the person\'s values in the activity log, and keeps the rows', function () {
    $user = erasableUser();
    $user->update(['first_name' => 'Erasmus2']);
    $activityIds = Activity::query()->where('subject_type', $user->getMorphClass())->where('subject_id', $user->id)->pluck('id');

    app(DeleteUserAction::class)->execute($user);

    foreach (Activity::query()->whereKey($activityIds)->get() as $activity) {
        $payload = json_encode([$activity->properties, $activity->attribute_changes]);

        expect($payload)->not->toContain('erase-me@example.test')
            ->and($payload)->not->toContain('Erasmus');
    }

    expect(Activity::query()->whereKey($activityIds)->count())->toBe($activityIds->count());
});

it('keeps the project names in the activity the person caused', function () {
    $user = erasableUser();
    $this->actingAs($user);
    $project = Project::factory()->create(['name' => 'Shop']);
    $projectActivityIds = Activity::query()->where('subject_type', $project->getMorphClass())->where('subject_id', $project->id)->pluck('id');

    app(DeleteUserAction::class)->execute($user);

    expect($projectActivityIds)->not->toBeEmpty();

    foreach (Activity::query()->whereKey($projectActivityIds)->get() as $activity) {
        expect(json_encode($activity->attribute_changes))->toContain('Shop');
    }
});

it('keeps unrelated credentials and redacts whole verified identifiers on keys with attribution', function () {
    $user = erasableUser();
    $user->forceFill(['last_login_ip' => '192.0.2.10'])->saveQuietly();
    $other = User::factory()->create();
    $keyAction = app(CreateApiKeyAction::class);
    $keyAction->execute($other, new ApiKeyData('Unlinked erase-me@example.test', [ApiKeyScopeEnum::ProjectsRead], null));
    $keyAction->execute($other, new ApiKeyData('Attributed Erasmus Gone', [ApiKeyScopeEnum::ProjectsRead], null));
    $unlinked = ApiKey::query()->where('name', 'Unlinked erase-me@example.test')->sole();
    $attributed = ApiKey::query()->where('name', 'Attributed Erasmus Gone')->sole();
    $description = 'ERASE-ME@EXAMPLE.TEST. ops.erase-me@example.test 192.0.2.10 192.0.2.100 erase-me Erasmus Gone.';
    DB::table('api_keys')->where('id', $attributed->id)->update([
        'created_by' => $user->id,
        'revoked_by' => $user->id,
        'revocation_note' => 'Owner request',
        'description' => $description,
        'metadata' => json_encode(['contact' => [$user->public_id], 'erase-me@example.test' => 'personal'], JSON_THROW_ON_ERROR),
    ]);
    $originalUnlinked = $unlinked->getRawOriginal();

    app(DeleteUserAction::class)->execute($user);

    expect($unlinked->refresh()->getRawOriginal())->toBe($originalUnlinked)
        ->and($attributed->refresh()->name)->toBe('Attributed Erasmus Gone')
        ->and($attributed->created_by)->toBeNull()
        ->and($attributed->revoked_by)->toBeNull()
        ->and($attributed->revocation_note)->toBeNull()
        ->and($attributed->description)->toBe('[erased]. ops.erase-me@example.test [erased] 192.0.2.100 erase-me Erasmus Gone.')
        ->and($attributed->metadata)->toBe(['contact' => ['[erased]']]);
});

it('keeps profile text in project activity while erasing a recorded IP', function (bool $isLegacy) {
    $user = User::factory()->unverified()->create([
        'first_name' => 'North',
        'last_name' => null,
        'username' => 'north-team',
        'email' => 'north@example.test',
        'last_login_ip' => '192.0.2.10',
    ]);
    $projectName = 'North Northbound north-team north@example.test';
    $this->actingAs($user);
    $project = Project::factory()->create(['name' => $projectName]);
    activity()->performedOn($project)->causedBy($user)->event('assigned')
        ->withProperties(['detail' => 'North Northbound north-team north@example.test.'])
        ->log('North north-team north@example.test, address 192.0.2.10');
    $activity = Activity::query()->where('event', 'assigned')->sole();
    $orchestrator = app(ErasureOrchestratorService::class);
    $request = DB::transaction(fn () => $orchestrator->begin($user));
    $subject = $request->readSubject();
    expect($subject['identifiers'])->toBe(['192.0.2.10']);

    if ($isLegacy) {
        unset($subject['verifiedLoginIdentifiers']);
        $subject['identifiers'] = [$user->email, $user->username, $user->name, '192.0.2.10'];
        $request->forceFill(['subject' => $subject])->save();
    }

    expect($orchestrator->run($request))->toBeTrue()
        ->and($activity->refresh()->description)->toBe('North north-team erased, address erased')
        ->and($activity->properties->get('detail'))->toBe('North Northbound north-team erased.')
        ->and(Activity::query()->where('subject_type', $project->getMorphClass())->where('subject_id', $project->id)
            ->where('event', 'created')->sole()->attribute_changes->get('attributes')['name'])->toBe($projectName);
})->with(['current snapshot' => false, 'older snapshot' => true]);

it('redacts anonymous auth failures only for the current verified email after assignment', function (bool $isVerified, bool $isLegacy) {
    $user = erasableUser();
    $now = now('UTC')->startOfSecond();
    DB::table('users')->where('id', $user->id)->update([
        'created_at' => $now->subMinutes(30),
        'email_set_at' => $now->subMinutes(20),
        'username_set_at' => $now->subMinutes(10),
        'email_verified_at' => $isVerified ? $now->subMinutes(20) : null,
    ]);
    DB::table('activity_log')->where('subject_type', $user->getMorphClass())->where('subject_id', $user->id)
        ->update(['created_at' => $now->subMinutes(30)]);

    $log = function (string $identifier, int $minutesAgo, string $logName = 'auth') use ($now): Activity {
        return Activity::query()->create([
            'public_id' => (string) Str::uuid7(),
            'log_name' => $logName,
            'description' => 'Authentication result',
            'event' => 'failed',
            'created_at' => $now->subMinutes($minutesAgo),
            'properties' => ['identifier' => $identifier, 'ip' => '192.0.2.11'],
        ]);
    };
    $currentEmail = $log('ERASE-ME@EXAMPLE.TEST', 15);
    $heldFailure = $log('erase-me@example.test', 4);
    DB::table('activity_log')->where('id', $heldFailure->id)->update(['retain_until' => $now->addDay()]);
    $unrelated = [
        $heldFailure,
        $log('erase-me@example.test', 21),
        $log('Erase-Me', 5),
        $log('erase-me', 10),
        $log('erase-me', 15),
        $log('Erasmus Gone', 5),
        $log('erase-me@example.test', 5, 'default'),
        $log('other-erase-me', 5),
    ];

    if (! $isVerified) {
        $unrelated[] = $currentEmail;
    }

    foreach ($unrelated as $entry) {
        $entry->refresh();
    }

    if ($isLegacy) {
        $orchestrator = app(ErasureOrchestratorService::class);
        $request = DB::transaction(fn () => $orchestrator->begin($user));
        $subject = $request->readSubject();
        unset($subject['verifiedLoginIdentifiers']);
        $subject['loginIdentifiers'] = [
            ['value' => $user->email, 'since' => $now->subMinutes(20)->toDateTimeString()],
            ['value' => $user->username, 'since' => $now->subMinutes(10)->toDateTimeString()],
        ];
        $request->forceFill(['subject' => $subject])->save();
        expect($orchestrator->run($request))->toBeTrue();
    } else {
        app(DeleteUserAction::class)->execute($user);
    }

    if ($isVerified) {
        expect($currentEmail->fresh()->properties->sortKeys()->all())->toBe(['identifier' => '[erased]', 'ip' => '[erased]']);
    }

    foreach ($unrelated as $entry) {
        expect($entry->fresh()->getRawOriginal('properties'))->toBe($entry->getRawOriginal('properties'));
    }
})->with([
    'verified email' => [true, false],
    'unverified email' => [false, false],
    'legacy snapshot with a verified email' => [true, true],
    'legacy snapshot with an unverified email' => [false, true],
]);

it('preserves audit verification after erasing sealed activity and an anonymous failed sign-in', function () {
    $user = erasableUser();
    $this->travel(2)->seconds();
    $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
    $failedLogin = Activity::query()->where('log_name', 'auth')->where('event', 'failed')->sole();
    $action = activity()->causedBy($user)->withProperties(['identifier' => 'request detail'])->log('Project action');

    $this->travel(6)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    expect($failedLogin->fresh()->getAttribute('content_hash'))->not->toBeNull()
        ->and($action->fresh()->getAttribute('content_hash'))->not->toBeNull();
    $this->artisan('audit:verify')->assertSuccessful();

    app(DeleteUserAction::class)->execute($user);

    expect($failedLogin->fresh()->properties->get('identifier'))->toBe('[erased]')
        ->and($action->fresh()->properties->get('identifier'))->toBe('[erased]');
    $this->artisan('audit:verify')->assertSuccessful();
    $this->travel(6)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('scrubs failed logins, the request data of the rows they caused and the alert history that names them', function () {
    $user = erasableUser();
    $project = Project::factory()->create();
    $this->travel(2)->seconds();
    $this->post('/login', ['email' => 'erase-me@example.test', 'password' => 'wrong-password']);
    $failedLogin = Activity::query()->where('event', 'failed')->latest('id')->firstOrFail();
    $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get(route('dashboard'));
    activity()->causedBy($user)->event('assigned')->log('Assigned');
    $causedRow = Activity::query()->where('event', 'assigned')->sole();
    $alertLog = AlertLog::query()->create([
        'uuid' => (string) Str::uuid(), 'project_id' => $project->id, 'event' => 'finding.new', 'severity' => 'high',
        'summary' => 'vendor/package: CVE (assigned to Erasmus Old)', 'subject_public_id' => $user->public_id, 'status' => AlertLog::QUEUED, 'deliveries' => [],
    ]);
    // Someone else's alert whose text happens to hold the same words: never touched.
    $otherAlertLog = AlertLog::query()->create([
        'uuid' => (string) Str::uuid(), 'project_id' => $project->id, 'event' => 'finding.new', 'severity' => 'high',
        'summary' => 'Erasmus Old% (assigned to Someone)', 'status' => AlertLog::QUEUED, 'deliveries' => [],
    ]);
    $reader = User::factory()->create();
    $reader->notifyNow(new AlertNotification(['id' => $alertLog->uuid, 'event' => 'finding.new', 'severity' => 'high', 'data' => ['assignee' => 'Erasmus Old']], 'Erasmus Old package (assigned to Erasmus Old)'));

    app(DeleteUserAction::class)->execute($user);

    expect($failedLogin->fresh()->properties->get('identifier'))->toBe('[erased]')
        ->and($causedRow->fresh()->properties->get('ip'))->toBe('[erased]')
        ->and($causedRow->fresh()->properties->get('user_agent'))->toBe('[erased]')
        ->and($alertLog->fresh()->summary)->toBe('vendor/package: CVE (assigned to [erased])')
        ->and($alertLog->fresh()->subject_public_id)->toBeNull()
        ->and($otherAlertLog->fresh()->summary)->toBe('Erasmus Old% (assigned to Someone)')
        ->and($reader->notifications()->sole()->data['body'])->toBe('Erasmus Old package (assigned to [erased])')
        ->and(User::withTrashed()->findOrFail($user->id)->locale)->toBe('en');
});

it('scrubs the alerts that name the person beyond the first ID page', function () {
    $user = erasableUser();
    $project = Project::factory()->create();
    $rows = array_map(fn (int $index): array => ['uuid' => (string) Str::uuid(), 'project_id' => $project->id, 'event' => 'finding.new', 'severity' => 'high',
        'summary' => "package {$index} (assigned to Erasmus Old)", 'subject_public_id' => $user->public_id, 'status' => AlertLog::QUEUED, 'deliveries' => '[]',
        'created_at' => now(), 'updated_at' => now()], range(1, 501));
    AlertLog::query()->insert($rows);
    $last = AlertLog::query()->latest('id')->firstOrFail();
    $reader = User::factory()->create();
    $reader->notifyNow(new AlertNotification(['id' => $last->uuid, 'event' => 'finding.new', 'severity' => 'high', 'data' => ['assignee' => 'Erasmus Old']], 'package 501 (assigned to Erasmus Old)'));

    app(DeleteUserAction::class)->execute($user);

    // The last alert sorts on the second page; its notification is scrubbed with it.
    expect(AlertLog::query()->where('subject_public_id', $user->public_id)->exists())->toBeFalse()
        ->and($last->fresh()->summary)->toBe('package 501 (assigned to [erased])')
        ->and($reader->notifications()->sole()->data['body'])->toBe('package 501 (assigned to [erased])');
});

it('lets only the executor holding a case advance or close it', function () {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));
    // Another executor holds it under a live lease.
    $erasureRequest->forceFill(['status' => ErasureRequest::STATUS_RUNNING, 'claim_token' => 'other-executor', 'claimed_until' => now()->addMinutes(10)])->save();

    expect(app(ErasureOrchestratorService::class)->run($erasureRequest->fresh()))->toBeTrue();

    $stored = $erasureRequest->fresh();
    expect($stored->status)->toBe(ErasureRequest::STATUS_RUNNING)
        ->and($stored->claim_token)->toBe('other-executor')
        ->and(collect($stored->steps)->pluck('status')->unique()->all())->toBe(['pending']);

    // Its lease runs out (a crashed executor): the case is taken over and closed once.
    $erasureRequest->forceFill(['claimed_until' => now()->subMinute()])->save();
    app(ErasureOrchestratorService::class)->run($erasureRequest->fresh());
    app(ErasureOrchestratorService::class)->run($erasureRequest->fresh());

    expect($erasureRequest->fresh()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and(Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->count())->toBe(1);
});

it('refuses a profile update and a new key that were authorised before the erasure began', function () {
    $user = erasableUser();
    DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));

    $this->actingAs($user)->patch(route('profile.update'), ['first_name' => 'Back', 'email' => 'back@example.test', 'locale' => 'en', 'timezone' => 'UTC'])->assertForbidden();

    expect(fn () => app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Late key', [ApiKeyScopeEnum::ProjectsRead], null)))
        ->toThrow(AuthorizationException::class);
    expect(ApiKey::query()->count())->toBe(1);
});

it('anonymises a key its owner named [erased], and a second run changes nothing', function () {
    $user = erasableUser();
    ApiKey::query()->sole()->forceFill(['name' => '[erased]', 'last_used_ip' => '198.51.100.7'])->save();
    $originalUuid = ApiKey::query()->sole()->public_id;

    app(DeleteUserAction::class)->execute($user);
    $apiKey = ApiKey::query()->sole();

    expect($apiKey->public_id)->not->toBe($originalUuid)
        ->and($apiKey->last_used_ip)->toBeNull()
        ->and($apiKey->isRevoked())->toBeTrue()
        ->and(app(ApiKeyErasureRepositoryService::class)->eraseForUser((string) $user->id, $user->public_id, 'anonymise', [], [], false)['anonymised'])->toBe(0);
});

it('deletes only the reset token of the person, never one that matches their name', function () {
    $user = erasableUser();
    DB::table('password_reset_tokens')->insert([
        ['email' => 'erase-me@example.test', 'token' => 'a', 'created_at' => now()],
        ['email' => $user->name, 'token' => 'b', 'created_at' => now()],
    ]);

    app(DeleteUserAction::class)->execute($user);

    expect(DB::table('password_reset_tokens')->pluck('email')->all())->toBe([$user->name]);
});

it('leaves an unreadable case untouched in a dry run', function () {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));
    DB::table('erasure_requests')->where('id', $erasureRequest->id)->update(['subject' => 'not-encrypted']);

    $this->artisan('excubia:resume-erasures', ['--dry-run' => true])->assertFailed();

    expect($erasureRequest->fresh()->status)->toBe(ErasureRequest::STATUS_PENDING)
        ->and($erasureRequest->fresh()->last_error_code)->toBeNull();
});

it('writes the completion entry without a causer or request data, and no logout row after a self-deletion', function () {
    $user = erasableUser();

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

    $audit = Activity::query()->where('event', ActivityEventEnum::ErasureCompleted->value)->sole();
    expect($audit->causer_id)->toBeNull()
        ->and($audit->properties->has('ip'))->toBeFalse()
        ->and(Activity::query()->where('event', 'logout')->where('causer_id', $user->id)->exists())->toBeFalse();
});

it('does not leave a deleted activity row with the request IP after self-erasure', function () {
    $user = erasableUser();
    $requestIp = '203.0.113.50';

    $this->withServerVariables(['REMOTE_ADDR' => $requestIp])
        ->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertRedirect('/');

    expect(Activity::query()->where('event', 'deleted')->count())->toBe(0)
        ->and(DB::table('activity_log')->where('properties', 'like', '%'.$requestIp.'%')->count())->toBe(0);
});

it('redacts a person erased while their alert waited in the queue', function () {
    $user = erasableUser();
    $reader = User::factory()->create();
    $job = new DeliverAlertJob('app:'.$reader->id, ['id' => (string) Str::uuid(), 'event' => 'finding.new', 'severity' => 'high', 'data' => (object) ['assignee' => $user->name]], 'pkg (assigned to '.$user->name.')', [], [$user->public_id => $user->name]);
    $name = $user->name;

    app(DeleteUserAction::class)->execute($user);
    app()->call([$job, 'handle']);

    expect(json_encode($reader->notifications()->sole()->data))->not->toContain($name)->toContain('[erased]');
});

it('erases idempotency records outside a transaction and resumes after a failure', function () {
    // Without a transaction connection the eraser sends its event at once, not after the commit,
    // so the listener sees the transaction the step really runs in.
    app()->instance(HttpBasicsEraser::class, new HttpBasicsEraser(app(Dispatcher::class), Cache::store('array')->getStore(), 'array', 'idempotency_records', null));
    $transactionLevels = [];
    Event::listen(SubjectErasedEvent::class, function () use (&$transactionLevels): void {
        $transactionLevels[] = DB::transactionLevel();

        if (count($transactionLevels) === 1) {
            throw new RuntimeException('The first run fails.');
        }
    });
    $testLevel = DB::transactionLevel();

    app(DeleteUserAction::class)->execute(erasableUser());
    $erasureRequest = ErasureRequest::query()->sole();

    expect($erasureRequest->status)->toBe(ErasureRequest::STATUS_FAILED)
        ->and($erasureRequest->last_error_code)->toBe('step_failed:http-basics');

    $this->artisan('excubia:resume-erasures')->assertSuccessful();

    expect($erasureRequest->fresh()->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and($transactionLevels)->toBe([$testLevel, $testLevel]);
});

it('lets an executor that lost the case neither run a step nor write', function (string $method, string $step) {
    $hasErased = false;
    Event::listen(SubjectErasedEvent::class, function () use (&$hasErased): void {
        $hasErased = true;
    });
    $user = erasableUser();
    DB::table('user_identities')->insert(['public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'issuer' => 'https://idp.example.test', 'subject' => 'sub-1', 'created_at' => now(), 'updated_at' => now()]);
    $erasureRequest = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));
    // The lease of "suspended" ran out and "successor" took the case over.
    $erasureRequest->forceFill(['status' => ErasureRequest::STATUS_RUNNING, 'claim_token' => 'successor', 'claimed_until' => now()->addMinutes(10)])->save();
    $runStep = new ReflectionMethod(ErasureOrchestratorService::class, $method);

    $isHeld = $runStep->invoke(app(ErasureOrchestratorService::class), $erasureRequest, $step, $erasureRequest->readSubject(), 'suspended');

    expect($isHeld)->toBeFalse()
        ->and($hasErased)->toBeFalse()
        ->and(DB::table('user_identities')->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($erasureRequest->fresh()->steps[$step]['status'])->toBe('pending');
})->with([['runFencedStep', 'oidc'], ['runBatchedStep', 'http-basics']]);

it('never writes the usage of a revoked key back', function () {
    $user = erasableUser();
    $apiKey = ApiKey::query()->sole();
    app(DeleteUserAction::class)->execute($user);
    $apiKey->refresh();

    app(ApiKeyRepositoryService::class)->recordUsage($apiKey, '198.51.100.9', 'late-client', new DateTimeImmutable);

    expect($apiKey->fresh()->last_used_ip)->toBeNull()
        ->and($apiKey->fresh()->last_used_user_agent)->toBeNull();
});

it('cuts an alert summary, never the assignee name, in the history and the notification', function () {
    $name = 'Erasmus Gone';
    $summary = ReportAlertsService::withAssignee(str_repeat('x', 700), $name, ReportAlertsService::SUMMARY_LENGTH);
    $notification = (new AlertNotification(['id' => (string) Str::uuid(), 'event' => 'finding.new', 'severity' => 'high', 'data' => (object) ['assignee' => $name]], $summary))->toArray(new stdClass);

    expect(mb_strlen($summary))->toBeLessThanOrEqual(ReportAlertsService::SUMMARY_LENGTH)
        ->and($summary)->toEndWith(' (assigned to '.$name.')')
        ->and($notification['body'])->toEndWith(' (assigned to '.$name.')')
        ->and(mb_strlen($notification['body']))->toBeLessThanOrEqual(300);
});

it('stores no name for an alert whose assignee was erased before it was dispatched', function () {
    $user = erasableUser();
    $project = Project::factory()->create();
    $name = $user->name;
    app(DeleteUserAction::class)->execute($user);

    app(AlertDispatcherService::class)->dispatch(AlertEventEnum::FindingNew, $project, 'pkg (assigned to '.$name.')', ['assignee' => $name], subject: 'pkg', subjectPublicId: $user->public_id);
    $alertLog = AlertLog::query()->latest('id')->firstOrFail();

    expect($alertLog->summary)->toBe('pkg (assigned to [erased])')
        ->and($alertLog->subject_public_id)->toBeNull();
});

it('repeats a step whose commit was recorded but not its after-commit work', function () {
    $user = erasableUser();
    $erasureRequest = DB::transaction(fn () => app(ErasureOrchestratorService::class)->begin($user));
    // As after a crash between the step's commit and its cache cleanup.
    $erasureRequest->forceFill(['steps' => [...$erasureRequest->steps, 'api-keys' => ['status' => 'committed', 'changed' => 1]]])->save();

    app(ErasureOrchestratorService::class)->run($erasureRequest->fresh());

    $stored = $erasureRequest->fresh();
    expect($stored->status)->toBe(ErasureRequest::STATUS_COMPLETED)
        ->and(ApiKey::query()->sole()->isRevoked())->toBeTrue();
});
