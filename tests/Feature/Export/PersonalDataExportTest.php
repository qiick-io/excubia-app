<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Project;
use App\Models\User;
use App\Services\ActivityRetentionService;
use App\Services\PersonalDataExportService;
use App\Services\SettingsRepositoryService;
use App\Services\UserIdentifierDatesService;
use Carbon\CarbonInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

/*
 * "Export my data" (#608, fleet F37): one JSON document through every package exporter plus
 * Excubia's own stores; the person's own data only, no secrets or digests, nothing written but
 * the audit entry.
 */

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
});

function exportSubject(): User
{
    $user = User::factory()->create([
        'email' => 'export-me@example.test',
        'username' => 'export-me',
        'first_name' => 'Exporta',
        'last_login_ip' => '198.51.100.7',
        'two_factor_secret' => encrypt('TOTPSECRETVALUE'),
        'two_factor_recovery_codes' => encrypt(json_encode(['RECOVERY-CODE-ONE'])),
        'two_factor_confirmed_at' => now(),
        'remember_token' => 'REMEMBER-TOKEN-VALUE',
    ]);
    app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Exporta laptop', [ApiKeyScopeEnum::ProjectsRead], null));
    DB::table('sessions')->insert(['id' => 'SESSION-ID-VALUE', 'user_id' => $user->id, 'ip_address' => '198.51.100.8', 'user_agent' => 'Firefox', 'payload' => 'PAYLOAD', 'last_activity' => now()->timestamp]);
    DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'RESET-TOKEN-DIGEST', 'created_at' => now()]);

    return $user;
}

function otherPerson(): User
{
    $other = User::factory()->create(['email' => 'someone-else@example.test', 'first_name' => 'Otherina', 'last_login_ip' => '203.0.113.99']);
    app(CreateApiKeyAction::class)->execute($other, new ApiKeyData('Otherina key', [ApiKeyScopeEnum::ProjectsRead], null));
    DB::table('sessions')->insert(['id' => 'OTHER-SESSION', 'user_id' => $other->id, 'ip_address' => '203.0.113.98', 'user_agent' => 'Opera', 'payload' => 'PAYLOAD', 'last_activity' => now()->timestamp]);

    return $other;
}

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('exports every package and Excubia\'s own stores in the F37 shape', function () {
    $user = exportSubject();

    $document = app(PersonalDataExportService::class)->export($user, 'cli');

    expect($document['product'])->toBe('excubia')
        ->and($document['exported_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/')
        ->and(array_keys($document['packages']))->toBe(['access', 'mcp-oauth', 'api-keys', 'oidc', 'outbound', 'http-basics', 'audit', 'settings', 'excubia']);

    foreach ($document['packages'] as $stores) {
        foreach ($stores as $store) {
            expect($store['basis'])->toBeIn(['provided', 'observed'])
                ->and(array_is_list($store['rows']))->toBeTrue();

            foreach ($store['rows'] as $row) {
                expect($row['basis'] ?? 'observed')->toBeIn(['provided', 'observed']);
            }
        }
    }

    $excubia = $document['packages']['excubia'];
    expect($excubia['users']['rows'][0])->toMatchArray(['basis' => 'provided', 'email' => 'export-me@example.test', 'first_name' => 'Exporta'])
        ->and($excubia['users']['rows'][1])->toMatchArray(['basis' => 'observed', 'last_login_ip' => '198.51.100.7'])
        ->and(array_slice($excubia['users']['rows'], 2))->toBe([
            ['basis' => 'provided', 'field' => 'password', 'value' => null, 'is_secret' => true],
            ['basis' => 'provided', 'field' => 'two_factor_secret', 'value' => null, 'is_secret' => true],
            ['basis' => 'provided', 'field' => 'two_factor_recovery_codes', 'value' => null, 'is_secret' => true],
        ])
        ->and($excubia['sessions']['rows'])->toHaveCount(1)
        ->and($excubia['password_reset_tokens']['rows'])->toHaveCount(1)
        ->and(json_encode($document['packages']['api-keys']))->toContain('Exporta laptop');
});

it('exports only scalar or null cells, with a setting\'s value and metadata as JSON text', function () {
    $user = exportSubject();
    $setting = ['scope' => 'user', 'scope_id' => $user->public_id, 'group' => 'export-test', 'value_version' => 1, 'revision' => 1, 'updated_by' => $user->public_id, 'created_at' => now(), 'updated_at' => now()];
    DB::table('settings')->insert([
        [...$setting, 'key' => 'export-test.layout', 'value' => '{"columns":["name","status"]}', 'encryption' => null, 'metadata' => '{"source":"profile"}'],
        [...$setting, 'key' => 'export-test.token', 'value' => '"CIPHERTEXT"', 'encryption' => 'v1', 'metadata' => null],
    ]);

    $document = app(PersonalDataExportService::class)->export($user, 'cli');

    foreach ($document['packages'] as $package => $stores) {
        foreach ($stores as $storeName => $store) {
            foreach ($store['rows'] as $row) {
                foreach ($row as $cell => $value) {
                    expect($value === null || is_scalar($value))->toBeTrue("{$package}.{$storeName}.{$cell} is not a scalar or null");
                }
            }
        }
    }

    [$layout, $token] = $document['packages']['settings']['settings']['rows'];
    expect(json_decode($layout['value'], true))->toBe(['columns' => ['name', 'status']])
        ->and(json_decode($layout['metadata'], true))->toBe(['source' => 'profile'])
        ->and($layout['is_secret'])->toBeFalse()
        ->and($token)->toMatchArray(['key' => 'export-test.token', 'value' => null, 'is_secret' => true, 'metadata' => null])
        ->and(json_encode($document))->not->toContain('CIPHERTEXT');
});

it('leaves out other people\'s data, secrets and internal digests', function () {
    $user = exportSubject();
    $other = otherPerson();
    $apiKey = ApiKey::query()->where('owner_id', $user->id)->sole();

    $json = json_encode(app(PersonalDataExportService::class)->export($user, 'cli'), JSON_THROW_ON_ERROR);

    foreach ([
        // Another person.
        $other->email, $other->public_id, 'Otherina', '203.0.113.99', '203.0.113.98', 'OTHER-SESSION',
        // Secrets and digests of the person.
        $user->getRawOriginal('password'), $user->getRawOriginal('two_factor_secret'), $user->getRawOriginal('two_factor_recovery_codes'),
        // The plaintext behind the 2FA ciphertext: a decrypting regression would leak these.
        'TOTPSECRETVALUE', 'RECOVERY-CODE-ONE',
        'REMEMBER-TOKEN-VALUE', 'SESSION-ID-VALUE', 'PAYLOAD', 'RESET-TOKEN-DIGEST', $apiKey->key_hash,
    ] as $forbidden) {
        expect($json)->not->toContain(trim(json_encode($forbidden, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '"'));
    }
});

it('writes nothing but one audit entry without the content', function () {
    $user = exportSubject();
    otherPerson();
    $tables = ['users', 'api_keys', 'principals', 'sessions', 'password_reset_tokens'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()]);
    $activityCount = Activity::query()->count();

    app(PersonalDataExportService::class)->export($user, 'profile', $user);

    foreach ($tables as $table) {
        expect(DB::table($table)->get()->toJson())->toBe($before[$table]);
    }

    $audit = Activity::query()->where('event', ActivityEventEnum::PersonalDataExported->value)->sole();
    expect($audit->subject_id)->toBe((string) $user->id)
        ->and($audit->causer_id)->toBe((string) $user->id)
        ->and($audit->properties['surface'])->toBe('profile')
        ->and(json_encode($audit->properties))->not->toContain('export-me')
        ->and(Activity::query()->count())->toBe($activityCount + 1);
});

it('lets only the signed-in person download their own data after confirming the password', function () {
    $user = exportSubject();
    $other = otherPerson();

    $this->get(route('profile.export'))->assertRedirect(route('login'));
    signInForConfirmation($this, $user);
    $this->get(route('profile.export'))->assertRedirect(route('password.confirm'));
    identityProof($this, 'recent');
    $response = $this->get(route('profile.export'));

    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDownload('excubia-personal-data-'.now()->utc()->format('Y-m-d').'.json');
    $content = $response->streamedContent();
    expect(data_get(json_decode($content, true, flags: JSON_THROW_ON_ERROR), 'packages.excubia.users.rows.0.email'))->toBe('export-me@example.test')
        ->and($content)->not->toContain($other->email);
});

it('explains when a throttled download can be retried', function () {
    $this->freezeTime();
    $user = exportSubject();
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');

    foreach (range(1, 5) as $attempt) {
        $this->get(route('profile.export'))->assertOk();
    }

    $this->travel(22)->minutes();

    $this->get(route('profile.export'))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '2280')
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertInertia(fn (Assert $page) => $page
            ->component('errors/error-page')
            ->has('auth.user')
            ->where('status', 429)
            ->where('retryAfterSeconds', 2280));

    $this->getJson(route('profile.export'))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '2280')
        ->assertJsonStructure(['message'])
        ->assertJsonMissingPath('component');

    $this->travel(38)->minutes();
    identityProof($this, 'recent');
    $this->get(route('profile.export'))->assertOk();
});

it('exports one user from the command and refuses an unknown one', function (bool $isUuidSelector) {
    $user = exportSubject();
    $selector = $isUuidSelector ? $user->public_id : $user->email;

    $this->artisan('excubia:export-personal-data', ['user' => $selector])
        ->expectsOutputToContain('"email": "export-me@example.test"')
        ->assertSuccessful();
    $this->artisan('excubia:export-personal-data', ['user' => (string) Str::uuid()])->assertFailed();

    expect(Activity::query()->where('event', ActivityEventEnum::PersonalDataExported->value)->sole()->properties['surface'])->toBe('cli');
})->with(['public UUID' => [true], 'email' => [false]]);

it('exports Excubia\'s own records: the person\'s in full, the ones they acted on as references', function () {
    $user = exportSubject();
    $other = otherPerson();
    $project = Project::factory()->create(['slug' => 'shop']);
    $now = now();
    $findingRow = fn (string $fingerprint, ?int $assignee, ?int $dismissedBy): array => [
        'public_id' => (string) Str::uuid7(), 'project_id' => $project->id, 'fingerprint' => str_pad($fingerprint, 64, '0'), 'check_id' => 'composer-audit', 'severity' => 'high', 'status' => 'open',
        'finding' => '{"title":"Project secret detail"}', 'first_seen_at' => $now, 'last_seen_at' => $now, 'assigned_user_id' => $assignee,
        'dismissed_by_user_id' => $dismissedBy, 'dismissed_at' => $dismissedBy === null ? null : $now, 'dismissed_reason' => $dismissedBy === null ? null : 'False positive by Exporta',
        'created_at' => $now, 'updated_at' => $now,
    ];
    DB::table('findings')->insert([$findingRow('a', $user->id, null), $findingRow('b', null, $user->id), $findingRow('c', $other->id, $other->id)]);
    $finding = DB::table('findings')->where('dismissed_by_user_id', $user->id)->first();
    DB::table('finding_events')->insert(['finding_id' => $finding->id, 'user_id' => $user->id, 'event' => 'dismissed', 'occurred_at' => $now]);
    $exception = $project->exceptionGroups()->create([
        'fingerprint' => str_repeat('a', 64), 'environment' => 'production', 'class' => 'RuntimeException',
        'message' => 'Private exception detail', 'frames' => [], 'previous' => [], 'context_kind' => 'unknown',
        'context_name' => '', 'count' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now, 'status' => 'open',
    ]);
    $exception->forceFill(['assigned_user_id' => $user->id])->save();
    $muteId = (string) Str::uuid7();
    DB::table('alert_mutes')->insert([
        ['public_id' => $muteId, 'project_id' => $project->id, 'event' => 'finding', 'label' => 'Muted by Exporta', 'user_id' => $user->id, 'created_at' => $now, 'updated_at' => $now],
        ['public_id' => (string) Str::uuid7(), 'project_id' => $project->id, 'event' => 'finding', 'label' => 'Muted by Otherina', 'user_id' => $other->id, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('user_project_pins')->insert(['user_id' => $user->id, 'project_id' => $project->id, 'position' => 1, 'created_at' => $now, 'updated_at' => $now]);
    DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => 'Exporta phone', 'credential_id' => 'CREDENTIAL-ID', 'credential' => '{"publicKey":"CREDENTIAL-KEY"}', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('agent_conversations')->insert(['id' => (string) Str::uuid(), 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id, 'title' => 'Why is shop slow', 'created_at' => $now, 'updated_at' => $now]);
    $conversationId = DB::table('agent_conversations')->value('id');
    DB::table('agent_conversation_messages')->insert(collect(['user' => 'Why is shop slow?', 'assistant' => 'Because of N+1.'])->map(fn (string $content, string $role): array => [
        'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'participant_type' => $user->getMorphClass(), 'participant_id' => $user->id, 'agent' => 'assistant',
        'role' => $role, 'content' => $content, 'attachments' => '[]', 'steps' => '[]', 'usage' => '{}', 'meta' => '{}', 'status' => 'done', 'created_at' => $now, 'updated_at' => $now,
    ])->values()->all());
    $this->travel(1)->seconds();
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'EXPORT-ME@example.test'])->log('Failed login attempt');
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => $other->email])->log('Failed login attempt');

    $document = app(PersonalDataExportService::class)->export($user, 'cli');
    $excubia = $document['packages']['excubia'];
    $json = json_encode($document, JSON_THROW_ON_ERROR);

    expect($excubia['findings']['rows'])->toHaveCount(2)
        ->and(collect($excubia['findings']['rows'])->pluck('action')->all())->toBe(['assigned', 'dismissed'])
        ->and($excubia['findings']['rows'][1]['dismissed_reason'])->toBe('False positive by Exporta')
        ->and($excubia['findings']['rows'][1]['id'])->toBe($finding->public_id)
        ->and($excubia['finding_events']['rows'][0]['finding_id'])->toBe($finding->public_id)
        ->and($excubia['exception_groups']['rows'][0]['id'])->toBe($exception->public_id)
        ->and($excubia['alert_mutes']['rows'])->toHaveCount(1)
        ->and($excubia['alert_mutes']['rows'][0]['id'])->toBe($muteId)
        ->and($excubia['user_project_pins']['rows'][0])->toMatchArray(['project' => 'shop', 'position' => 1])
        ->and($excubia['passkeys']['rows'][0]['name'])->toBe('Exporta phone')
        // A question and its answer can share a second, so their order is not part of the contract.
        ->and(collect($excubia['agent_conversation_messages']['rows'])->pluck('basis', 'role')->sortKeys()->all())->toBe(['assistant' => 'observed', 'user' => 'provided'])
        ->and($excubia['activity_log']['rows'])->toHaveCount(1)
        ->and($json)->not->toContain('Project secret detail', 'Private exception detail')
        ->and($json)->not->toContain('Muted by')
        ->and($json)->not->toContain('CREDENTIAL');
});

it('leaves out failed sign-ins from before the account existed', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'export-me@example.test', 'password' => 'typed']));
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'export-me'])->log('Failed login attempt');
    };
    $this->freezeSecond();
    $attempt();
    app(DeleteUserAction::class)->execute(exportSubject());
    $tombstone = User::onlyTrashed()->sole();
    expect($tombstone->email_set_at)->toBeNull()->and($tombstone->username_set_at)->toBeNull();

    $this->travel(1)->days();
    $attempt();
    $this->travel(1)->seconds();
    $user = exportSubject();
    $attempt();
    $this->travel(1)->hours();
    $attempt();

    $failedSignIns = collect(app(PersonalDataExportService::class)->export($user, 'cli')['packages']['excubia']['activity_log']['rows'])->where('event', 'failed');

    // The second of the creation stays out: an attempt in it can be earlier.
    expect($failedSignIns->pluck('at')->all())->toBe([$user->created_at?->addHour()->toRfc3339String()]);
});

it('exports failed sign-ins only for the account’s verified email', function (bool $isVerified): void {
    $this->freezeSecond();
    $user = User::factory()->create([
        'email' => 'current@example.test',
        'username' => 'another-login',
        'email_verified_at' => $isVerified ? now() : null,
    ]);

    $this->travel(2)->seconds();
    event(new Failed('web', null, ['email' => $user->username]));
    $this->travel(1)->seconds();
    event(new Failed('web', null, ['email' => 'CURRENT@EXAMPLE.TEST']));

    $rows = app(PersonalDataExportService::class)->export($user->refresh(), 'cli')['packages']['excubia']['activity_log']['rows'];

    expect($rows)->toBe($isVerified ? [['event' => 'failed', 'at' => now('UTC')->toRfc3339String()]] : []);
})->with(['verified email' => true, 'unverified email' => false]);

it('leaves out failed sign-ins from before the account got its current email', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
    };
    $failedSignIns = static fn (User $user): array => collect(app(PersonalDataExportService::class)->export($user->refresh(), 'cli')['packages']['excubia']['activity_log']['rows'])
        ->where('event', 'failed')->pluck('at')->all();
    $this->freezeSecond();
    $user = exportSubject();
    $this->travel(1)->hours();
    $attempt();

    $this->travel(1)->hours();
    $user->update(['email' => 'freed@example.test']);
    $user->markEmailAsVerified();
    $this->travel(1)->hours();
    $attempt();
    $sinceEmail = now('UTC')->toRfc3339String();
    expect($failedSignIns($user))->toBe([$sinceEmail]);

    $this->travel(1)->hours();
    $user->update(['username' => 'freed-name']);
    // Another change of the account does not move the date.
    $this->travel(1)->hours();
    $attempt();
    $afterUsernameChange = now('UTC')->toRfc3339String();
    $this->travel(1)->hours();
    $user->update(['first_name' => 'Renamed']);

    expect($failedSignIns($user))->toBe([$sinceEmail, $afterUsernameChange]);
});

/** One failed sign-in on `freed@example.test` and one on `freed-name`. */
function failOnFreedIdentifiers(): void
{
    event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
}

function exportedFailures(User $user): int
{
    return collect(app(PersonalDataExportService::class)->export($user->refresh(), 'cli')['packages']['excubia']['activity_log']['rows'])->where('event', 'failed')->count();
}

it('leaves out attempts in the second the account got the value', function (bool $isNewAccount): void {
    $user = $isNewAccount ? null : exportSubject();
    $this->travel(1)->hours();
    $this->freezeSecond();
    failOnFreedIdentifiers();
    if ($user === null) {
        $user = User::factory()->create(['email' => 'freed@example.test', 'username' => 'freed-name']);
    } else {
        $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
        $user->markEmailAsVerified();
    }
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(1);
})->with(['new account' => true, 'changed account' => false]);

it('leaves out attempts from before a change whose activity entry was purged', function (): void {
    // The purge requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    app(ActivityRetentionService::class)->applyPolicy();
    $user = exportSubject();
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $user->markEmailAsVerified();
    $this->travel(1)->days();
    failOnFreedIdentifiers();

    $this->travel(400)->days();
    $this->artisan('audit:prune')->assertSuccessful();

    expect(DB::table('activity_log')->whereNotNull('attribute_changes->attributes->email')->count())->toBe(0)
        ->and(DB::table('activity_log')->where('event', 'failed')->count())->toBe(4)
        ->and(exportedFailures($user))->toBe(1);
});

it('never lists attempts from before the account existed, even when its other dates say so', function (): void {
    $user = exportSubject();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $user->markEmailAsVerified();
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    DB::table('users')->where('id', $user->id)->update(['created_at' => now('UTC'), 'email_set_at' => now('UTC')->subDays(2), 'username_set_at' => now('UTC')->subDays(2)]);
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(1);
});

it('starts existing accounts at the migration, whatever their activity says', function (): void {
    $this->freezeSecond();
    $user = exportSubject();
    $withoutUsername = User::factory()->create(['username' => null]);
    // An old entry can outlive the entry of the last change, for example under legal hold.
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $user->markEmailAsVerified();
    DB::table('activity_log')->update(['retain_until' => now('UTC')->addYears(5)]);
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    DB::table('users')->update(['email_set_at' => null, 'username_set_at' => null]);
    expect(exportedFailures($user))->toBe(0);

    // MySQL commits the schema change and with it the rows of this test, so the next test starts afresh.
    RefreshDatabaseState::$migrated = false;
    (require database_path('migrations/2026_12_23_080000_add_identifier_dates_to_users.php'))->up();

    expect($user->refresh()->email_set_at?->equalTo(now()))->toBeTrue()
        ->and($user->username_set_at?->equalTo(now()))->toBeTrue()
        ->and($withoutUsername->refresh()->username_set_at)->toBeNull()
        ->and(exportedFailures($user))->toBe(0);
    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(1);
});

/** Whether the database clock, in UTC, gave both dates just now. PostgreSQL rounds to the second. */
function wasJustDated(User $user, CarbonInterface $since): bool
{
    return collect([$user->email_set_at, $user->username_set_at])
        ->every(fn (?CarbonInterface $setAt): bool => $setAt !== null && $setAt->betweenIncluded($since, $since->copy()->addSeconds(5)));
}

it('dates accounts and changes the previous release writes', function (): void {
    $columns = array_diff_key((array) DB::table('users')->find(User::factory()->create()->id), array_flip(['id', 'email_set_at', 'username_set_at']));
    // The test transaction is older than this, and must not give the date.
    sleep(2);
    $insertedAt = now()->startOfSecond();
    $id = DB::table('users')->insertGetId([...$columns, 'public_id' => (string) Str::uuid7(), 'email' => 'previous@example.test', 'username' => 'previous-release']);
    $user = User::query()->findOrFail($id);
    expect(wasJustDated($user, $insertedAt))->toBeTrue();

    // An account that had its values for a while, and attempts on the ones it takes over.
    $aWhileAgo = now('UTC')->subDays(10)->startOfSecond();
    DB::table('users')->where('id', $id)->update(['created_at' => $aWhileAgo, 'email_set_at' => $aWhileAgo, 'username_set_at' => $aWhileAgo]);
    $this->travel(-5)->days();
    failOnFreedIdentifiers();
    $this->travelBack();

    DB::table('users')->where('id', $id)->update(['first_name' => 'Renamed']);
    expect($user->refresh()->email_set_at?->equalTo($aWhileAgo))->toBeTrue()
        ->and($user->username_set_at?->equalTo($aWhileAgo))->toBeTrue();

    // No activity entry: the date alone must hold once the entry of the change is purged.
    $changedAt = now()->startOfSecond();
    DB::table('users')->where('id', $id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    expect(wasJustDated($user->refresh(), $changedAt))->toBeTrue()
        ->and(exportedFailures($user))->toBe(0);

    $this->travel(1)->minutes();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(1);

    DB::table('users')->where('id', $id)->update(['username' => null]);
    expect($user->refresh()->username_set_at)->toBeNull();
});

it('dates nothing and lists nothing while the database refuses the triggers, until an upgrade can create them', function (): void {
    $refusal = null;
    DB::connection()->beforeExecuting(function (string $query) use (&$refusal): void {
        if ($refusal !== null && preg_match('/create trigger users_date_/', $query) === 1) {
            throw new QueryException('default', $query, [], $refusal);
        }
    });
    $refusal = new PDOException('You do not have the SUPER privilege and binary logging is enabled.');
    $refusal->errorInfo = ['HY000', 1419, $refusal->getMessage()];
    Log::spy();
    RefreshDatabaseState::$migrated = false;
    $migration = require database_path('migrations/2026_12_23_080000_add_identifier_dates_to_users.php');
    $migration->down();
    config(['cache.default' => 'database']);
    Process::fake();
    // With --no-migrate the columns are still missing: nothing to install yet.
    $this->artisan('excubia:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRIGGER privilege')->assertSuccessful();
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeFalse();
    $migration->up();
    Log::shouldHaveReceived('warning')->once();

    // This release writes both values, the previous one changes them, and the entries are purged.
    $user = exportSubject();
    $user->update(['email' => 'mine@example.test', 'username' => 'mine']);
    expect($user->refresh()->email_set_at)->toBeNull()->and($user->username_set_at)->toBeNull();
    failOnFreedIdentifiers();
    DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $user->refresh()->markEmailAsVerified();
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    // Not even a date left from elsewhere counts without the triggers.
    DB::table('users')->update(['email_set_at' => now('UTC')->subDays(2), 'username_set_at' => now('UTC')->subDays(2)]);
    expect(exportedFailures($user))->toBe(0);

    $this->artisan('excubia:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Grant it the TRIGGER privilege')->assertSuccessful();
    expect(exportedFailures($user))->toBe(0);

    // Once the privilege is granted, the next upgrade starts every account.
    $refusal = null;
    $this->artisan('excubia:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRIGGER privilege')->assertSuccessful();
    expect(exportedFailures($user))->toBe(0);
    $this->travel(2)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(1);
});

it('never moves a date back that the database wrote while every account got its start', function (): void {
    $user = exportSubject();
    RefreshDatabaseState::$migrated = false;
    DB::table('users')->update(['email_set_at' => null, 'username_set_at' => null]);
    $hasChanged = false;
    DB::connection()->beforeExecuting(function (string $query) use ($user, &$hasChanged): void {
        // The previous release changes both values just before the start is written.
        if (! $hasChanged && preg_match('/^update .users. set .email_set_at. = /', $query) === 1) {
            $hasChanged = true;
            DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
        }
    });
    $changedAt = now()->startOfSecond();

    // The start is older than the change, which has the time of the database.
    $this->travel(-1)->hours();
    app(UserIdentifierDatesService::class)->install();
    $this->travelBack();

    expect($hasChanged)->toBeTrue()
        ->and(wasJustDated($user->refresh(), $changedAt))->toBeTrue();
});

it('finishes an interrupted installation with the next upgrade', function (string $interruptedAt): void {
    $user = exportSubject();
    DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    $longAgo = now('UTC')->subDays(10);
    DB::table('users')->update(['created_at' => $longAgo, 'email_set_at' => $longAgo, 'username_set_at' => $longAgo]);
    failOnFreedIdentifiers();
    RefreshDatabaseState::$migrated = false;
    $isInterrupted = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$isInterrupted, $interruptedAt): void {
        if ($isInterrupted && preg_match($interruptedAt, $query) === 1) {
            throw new RuntimeException('Interrupted.');
        }
    });
    expect(fn () => app(UserIdentifierDatesService::class)->install())->toThrow(RuntimeException::class, 'Interrupted.');
    $isInterrupted = false;

    // Another process: the triggers are there, but not every account has its start.
    app()->forgetInstance(UserIdentifierDatesService::class);
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeFalse()
        ->and(exportedFailures($user))->toBe(0);

    config(['cache.default' => 'database']);
    Process::fake();
    $upgradedAt = now()->startOfSecond();
    $this->artisan('excubia:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();

    app()->forgetInstance(UserIdentifierDatesService::class);
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeTrue()
        ->and(wasJustDated($user->refresh(), $upgradedAt))->toBeTrue()
        ->and(exportedFailures($user))->toBe(0);
})->with([
    'before new accounts are dated' => '/users_fill_identifier_dates on|users_fill_identifier_dates after|email_set_at set default/',
    'before the email dates' => '/^update .users. set .email_set_at. = /',
    'before the username dates' => '/^update .users. set .username_set_at. = /',
    'before it is recorded' => '/^insert into .user_identifier_date_installations/',
]);

it('fails closed: an exporter error yields no document and no audit entry', function () {
    $user = exportSubject();
    // The OIDC store fails mid-document, after the earlier packages were already read.
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'user_identities')) {
            throw new RuntimeException('OIDC store unreadable.');
        }
    });

    $response = $this->get(route('profile.export'));

    $response->assertServerError()->assertHeaderMissing('Content-Disposition');
    expect(fn () => $this->artisan('excubia:export-personal-data', ['user' => $user->public_id])->run())
        ->toThrow(RuntimeException::class, 'OIDC store unreadable.');
    expect(Activity::query()->where('event', ActivityEventEnum::PersonalDataExported->value)->exists())->toBeFalse();
});

it('streams every session across batches while omitting internal session IDs', function () {
    $user = exportSubject();
    $sessions = [];

    foreach (range(1, 205) as $position) {
        $sessions[] = ['id' => 'hidden-session-'.$position, 'user_id' => $user->id, 'ip_address' => '198.51.100.8',
            'user_agent' => 'Browser '.$position, 'payload' => 'PRIVATE', 'last_activity' => now()->timestamp];
    }

    DB::table('sessions')->insert($sessions);
    $stream = app(PersonalDataExportService::class)->openStream($user, 'cli');

    try {
        $content = stream_get_contents($stream);
    } finally {
        fclose($stream);
    }

    $document = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    $rows = $document['packages']['excubia']['sessions']['rows'];

    expect($rows)->toHaveCount(206)
        ->and(array_column($rows, 'user_agent'))->toContain('Browser 205')
        ->and($content)->not->toContain('hidden-session-', 'PRIVATE');
});
