<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Project;
use App\Models\User;
use App\Services\PersonalDataExportService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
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
    expect($response->json('packages.excubia.users.rows.0.email'))->toBe('export-me@example.test')
        ->and($response->getContent())->not->toContain($other->email);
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

it('exports one user from the command and refuses an unknown one', function () {
    $user = exportSubject();

    $this->artisan('excubia:export-personal-data', ['user' => $user->public_id])
        ->expectsOutputToContain('"email": "export-me@example.test"')
        ->assertSuccessful();
    $this->artisan('excubia:export-personal-data', ['user' => (string) Str::uuid()])->assertFailed();

    expect(Activity::query()->where('event', ActivityEventEnum::PersonalDataExported->value)->sole()->properties['surface'])->toBe('cli');
});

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

it('leaves out failed sign-ins from before the account, made under an address someone else held', function () {
    $this->travelTo(now()->startOfSecond());
    $recordAttempt = fn () => activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'export-me@example.test'])->log('Failed login attempt');
    $recordAttempt();
    $this->travel(1)->seconds();
    $user = exportSubject();
    $recordAttempt();
    $createdAt = now()->utc()->toRfc3339String();
    $this->travel(1)->hours();
    $recordAttempt();

    $rows = app(PersonalDataExportService::class)->export($user, 'cli')['packages']['excubia']['activity_log']['rows'];

    expect(array_column($rows, 'at'))->toBe([$createdAt, now()->utc()->toRfc3339String()]);
});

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
