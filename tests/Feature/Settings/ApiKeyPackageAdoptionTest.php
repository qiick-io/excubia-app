<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RecordApiKeyUseAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\User;
use App\Notifications\ApiKeyExpiringNotification;
use App\Services\ApiKeyDiagnosticReporterService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\LifetimePolicyContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\RotationService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * What adopting qiick/laravel-api-keys 0.3 adds to personal API keys (docs/adoption-plan.md §1):
 * the reference schema's guarantees, the v2 checksum, the owner principal rule, fail-closed
 * resource restrictions, day quotas, and the attribution columns of use, rotation and revocation.
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    Route::middleware(AuthenticateApiKeyMiddleware::class.':projects:read')
        ->get('/__test/adopted-api-key', fn () => response()->json(['ok' => true]));
});

function adoptedKeyOwner(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
}

function adoptedPlainKey(User $owner): string
{
    return app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Adopted', [ApiKeyScopeEnum::ProjectsRead], null));
}

function callAdoptedKey(string $plainKey, array $headers = []): TestResponse
{
    return test()->withHeaders(['Authorization' => 'Bearer '.$plainKey, ...$headers])->getJson('/__test/adopted-api-key');
}

it('names exactly one row per public prefix', function () {
    $apiKey = ApiKey::factory()->create();

    expect(fn () => ApiKey::factory()->create(['key_prefix' => $apiKey->key_prefix]))
        ->toThrow(QueryException::class);
});

it('requires an owner principal and refuses to delete a principal that still owns a key', function () {
    $apiKey = ApiKey::factory()->create();

    // Each refused write runs in its own savepoint: PostgreSQL aborts the test transaction otherwise.
    expect(fn () => DB::transaction(fn () => ApiKey::factory()->create(['owner_principal_id' => null])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('principals')->where('id', $apiKey->owner_principal_id)->delete()))->toThrow(QueryException::class)
        ->and(ApiKey::query()->whereKey($apiKey->id)->exists())->toBeTrue();
});

it('refuses a token whose checksum does not match, without trying the secret', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    $lastCharacter = substr($plainKey, -1);
    $tamperedKey = substr($plainKey, 0, -1).($lastCharacter === 'a' ? 'b' : 'a');

    callAdoptedKey($plainKey)->assertOk();
    callAdoptedKey($tamperedKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
});

it('refuses the key of a deactivated owner principal even while the user is active', function () {
    $owner = adoptedKeyOwner();
    $plainKey = adoptedPlainKey($owner);
    callAdoptedKey($plainKey)->assertOk();

    DB::table('principals')->where('user_id', $owner->id)->update(['deactivated_at' => now()]);

    callAdoptedKey($plainKey)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token')
        ->assertJsonPath('message', 'The API key owner is no longer active.');
});

it('refuses a key that carries resource restrictions Excubia does not evaluate', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    ApiKey::query()->sole()->forceFill(['restrictions' => [
        'v' => 1,
        'resources' => [['type' => 'project', 'values' => ['billing'], 'mode' => 'allow']],
    ]])->save();

    callAdoptedKey($plainKey)
        ->assertForbidden()
        ->assertJsonPath('error', 'request_not_allowed')
        ->assertHeaderMissing('WWW-Authenticate');
});

it('enforces a request restriction on the origin', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    ApiKey::query()->sole()->forceFill(['restrictions' => [
        'v' => 1,
        'request' => ['origins' => ['https://app.example.com']],
    ]])->save();

    callAdoptedKey($plainKey, ['Origin' => 'https://app.example.com'])->assertOk();
    callAdoptedKey($plainKey, ['Origin' => 'https://app.example.com.evil.test'])
        ->assertForbidden()
        ->assertJsonPath('error', 'request_not_allowed');
});

it('enforces the per-key day quota', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    ApiKey::query()->sole()->forceFill(['rate_limit_per_day' => 2])->save();

    callAdoptedKey($plainKey)->assertOk();
    callAdoptedKey($plainKey)->assertOk();
    callAdoptedKey($plainKey)
        ->assertTooManyRequests()
        ->assertJsonPath('error', 'too_many_requests')
        ->assertHeader('X-RateLimit-Limit', '2');
});

it('records the user agent of the last use', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());

    callAdoptedKey($plainKey, ['User-Agent' => 'claude-code/2.0'])->assertOk();

    expect(ApiKey::query()->sole()->last_used_user_agent)->toBe('claude-code/2.0');
});

it('keeps the prefix on rotation and stamps the rotation', function () {
    Date::setTestNow('2026-11-25 12:00:00');
    $owner = adoptedKeyOwner();
    adoptedPlainKey($owner);
    $apiKey = ApiKey::query()->sole();
    $prefixBefore = $apiKey->key_prefix;

    $this->actingAs($owner)->post(route('api-keys.rotate', $apiKey))->assertRedirect(route('api-keys.index'));
    $apiKey->refresh();

    expect($apiKey->key_prefix)->toBe($prefixBefore)
        ->and($apiKey->previous_key_prefix)->toBeNull()
        ->and($apiKey->last_rotated_at?->toDateTimeString())->toBe('2026-11-25 12:00:00')
        ->and($apiKey->token_version)->toBe(2);
});

it('resets the expiry notice on rotation only when the expiry changes', function (bool $hasExpiry) {
    $owner = adoptedKeyOwner();
    $apiKey = ApiKey::factory()->for($owner, 'owner')->create(['expires_at' => $hasExpiry ? now()->addDays(5) : null]);
    $notice = ['expiry_notified_at' => now(), 'expiry_notice_claimed_at' => now(), 'expiry_notice_claim_token' => 'claim'];
    DB::table('api_keys')->where('id', $apiKey->id)->update($notice);

    app(RotateApiKeyAction::class)->execute($apiKey->refresh(), $owner);

    foreach (array_keys($notice) as $column) {
        expect(DB::table('api_keys')->where('id', $apiKey->id)->value($column) === null)->toBe(! $hasExpiry);
    }
})->with(['kept expiry' => true, 'new expiry' => false]);

it('records who revoked a key and why', function () {
    $owner = adoptedKeyOwner();
    adoptedPlainKey($owner);
    $apiKey = ApiKey::query()->sole();

    $this->actingAs($owner)->delete(route('api-keys.destroy', $apiKey))
        ->assertRedirect(route('api-keys.index', ['trashed' => 'all']));
    $apiKey->refresh();

    expect($apiKey->revoked_by)->toBe($owner->id)
        ->and($apiKey->revocation_reason)->toBe('user');
});

it('records a revocation by someone other than the owner, and by the system', function () {
    $owner = adoptedKeyOwner();
    $admin = adoptedKeyOwner();
    $byAdmin = ApiKey::factory()->for($owner, 'owner')->create();
    $bySystem = ApiKey::factory()->for($owner, 'owner')->create();

    app(RevokeApiKeyAction::class)->execute($byAdmin, $admin);
    app(RevokeApiKeyAction::class)->execute($bySystem);
    app(RevokeApiKeyAction::class)->execute($bySystem->fresh(), $admin);

    expect($byAdmin->fresh()->revocation_reason)->toBe('admin')
        ->and($byAdmin->fresh()->revoked_by)->toBe($admin->id)
        ->and($bySystem->fresh()->revocation_reason)->toBe('system')
        ->and($bySystem->fresh()->revoked_by)->toBeNull();
});

it('refuses with 409 a rotation the lifetime policy forbids', function () {
    config(['api-keys.max_lifetime_days' => 30]);
    app()->forgetInstance(LifetimePolicyContract::class);
    app()->forgetInstance(RotationService::class);
    $owner = adoptedKeyOwner();
    $apiKey = ApiKey::factory()->for($owner, 'owner')->create(['expires_at' => now()->addDays(90)]);

    expect(fn () => app(RotateApiKeyAction::class)->execute($apiKey, $owner))
        ->toThrow(HttpException::class);
});

it('exposes the key row through the package record contract without its hashes', function () {
    $apiKey = ApiKey::factory()->create([
        'description' => 'CI pipeline',
        'metadata' => ['labels' => ['ci']],
        'revocation_reason' => 'exposure',
        'exposure_source' => 'manual',
    ]);
    $record = ApiKey::query()->findOrFail($apiKey->id);

    expect($record->id())->toBe($apiKey->id)
        ->and($record->publicId())->toBe($apiKey->public_id)
        ->and($record->description())->toBe('CI pipeline')
        ->and($record->metadata())->toBe(['labels' => ['ci']])
        ->and($record->oauthClientId())->toBeNull()
        ->and($record->credentialKind())->toBe(CredentialKindEnum::ApiKey)
        ->and($record->revocationReason())->toBe(ApiKeyRevocationReasonEnum::Exposure)
        ->and($record->revokedByIdentifier())->toBeNull()
        ->and($record->revocationNote())->toBeNull()
        ->and($record->exposedAt())->toBeNull()
        ->and($record->exposureSource())->toBe('manual')
        ->and($record->lastRotatedAt())->toBeNull()
        ->and($record->ownerIdentifier())->toBe($apiKey->owner_id)
        ->and($record->ownerPrincipalIdentifier())->toBe($apiKey->owner_principal_id)
        ->and($record->ownerKind())->toBe('user')
        ->and($record->createdByIdentifier())->toBe($apiKey->created_by)
        ->and($record->expiryNotifiedAt())->toBeNull()
        ->and($record->expiryNoticeClaimedAt())->toBeNull()
        ->and($record->lastUsedUserAgent())->toBeNull()
        ->and($record->attributes())->not->toHaveKey('key_hash')
        ->and($record->attributes())->not->toHaveKey('previous_key_hash');

    $record->forceFill(['credential_kind' => 'unknown']);

    expect($record->credentialKind())->toBe(CredentialKindEnum::OauthGrant);
});

it('finds a key by its public id and never reports legacy keys', function () {
    $apiKey = ApiKey::factory()->create();
    $repository = app(ApiKeyRepositoryContract::class);

    expect($repository->findByPublicId($apiKey->public_id)?->is($apiKey))->toBeTrue()
        ->and($repository->findByPublicId((string) Str::uuid()))->toBeNull()
        ->and($repository->findActiveLegacy())->toBe([]);
});

it('releases a claimed expiry notice so the next run can claim it again', function () {
    $apiKey = ApiKey::factory()->create(['expires_at' => now()->addDays(3)]);
    $repository = app(ApiKeyRepositoryContract::class);
    $now = now()->toDateTimeImmutable();

    expect($repository->claimExpiryNotice($apiKey, $now, 900, 'token'))->toBeTrue();

    $repository->releaseExpiryNotice($apiKey, 'token');

    expect($apiKey->fresh()->expiry_notice_claimed_at)->toBeNull()
        ->and($apiKey->fresh()->expiry_notice_claim_token)->toBeNull()
        ->and($repository->claimExpiryNotice($apiKey, $now, 900, 'next'))->toBeTrue();
});

it('lists the scope vocabulary from the scope enum', function () {
    $vocabulary = app(ScopeVocabularyContract::class);

    expect($vocabulary->all())->toBe(ApiKeyScopeEnum::values())
        ->and($vocabulary->contains('projects:read'))->toBeTrue()
        ->and($vocabulary->contains('rest:read'))->toBeFalse();
});

it('renders the expiry notice by mail and in the bell without the secret', function () {
    $apiKey = ApiKey::factory()->create(['name' => 'Deploy bot']);
    $notification = new ApiKeyExpiringNotification($apiKey->public_id, new DateTimeImmutable('2026-12-01T09:00:00+00:00'));
    $owner = $apiKey->owner;

    $mail = $notification->toMail($owner);
    $bell = $notification->toArray($owner);

    expect($notification->via($owner))->toBe(['database', 'mail'])
        ->and($mail->subject)->toContain('Deploy bot')
        ->and(implode(' ', $mail->introLines))->toContain($apiKey->key_prefix)
        ->and($bell['type'])->toBe('api_key_expiring')
        ->and($bell['key_prefix'])->toBe($apiKey->key_prefix)
        ->and($bell['expires_at'])->toBe('2026-12-01T09:00:00+00:00')
        ->and(json_encode($bell))->not->toContain($apiKey->key_hash);
});

it('denies a key whose stored IP allowlist is corrupted instead of reading it as no restriction', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    DB::table('api_keys')->update(['ip_allowlist' => '["203.0.113.10"']);

    callAdoptedKey($plainKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'MySQL and PostgreSQL refuse invalid JSON at the column; only SQLite can store it');

it('denies a key whose stored IP allowlist holds the whole IPv4-mapped block', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    DB::table('api_keys')->update(['ip_allowlist' => '["::ffff:0:0/96"]']);

    callAdoptedKey($plainKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
});

it('reports a malformed stored IP allowlist after the response, once per key per hour', function (string $storedAllowlist) {
    Exceptions::fake();
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    DB::table('api_keys')->update(['ip_allowlist' => $storedAllowlist]);
    $isReported = fn (UnexpectedValueException $exception): bool => str_contains($exception->getMessage(), 'The stored ip_allowlist of API key');

    callAdoptedKey($plainKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    callAdoptedKey($plainKey)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    Exceptions::assertReported($isReported);
    Exceptions::assertReportedCount(1);

    $this->travel(61)->minutes();
    callAdoptedKey($plainKey)->assertUnauthorized();
    Exceptions::assertReportedCount(2);
})->with([
    'an object' => ['{}'],
    'JSON null' => ['null'],
]);

it('reports API key diagnostics only once the response is sent', function () {
    Exceptions::fake();
    $reporter = app(ApiKeyDiagnosticReporterService::class);

    $reporter(new UnexpectedValueException('The stored ip_allowlist of API key k1 is not a JSON list: the key is denied.'));
    $reporter(new UnexpectedValueException('The stored ip_allowlist of API key k1 is not a JSON list: the key is denied.'));
    $reporter(new RuntimeException('usage stamp failed'));
    $reporter(new RuntimeException('usage stamp failed'));
    Exceptions::assertNothingReported();

    app(DeferredCallbackCollection::class)->invoke();

    // The stored-data diagnostic is throttled per key and problem; any other failure is never dropped.
    Exceptions::assertReportedCount(3);
});

it('refuses IPv4-mapped IPv6 allowlist entries, which the matcher turns into IPv4', function (string $entry) {
    $this->actingAs(adoptedKeyOwner())
        ->post(route('api-keys.store'), ['name' => 'Mapped', 'scopes' => ['projects:read'], 'ip_allowlist' => [$entry], 'expires_at' => now()->addDays(30)->toIso8601String()])
        ->assertSessionHasErrors('ip_allowlist.0');

    expect(ApiKey::query()->count())->toBe(0);
})->with([
    'mapped /96 makes the list unusable' => ['::ffff:0.0.0.0/96'],
    'mapped prefix below /96 makes the list unusable' => ['::ffff:203.0.113.0/64'],
    'mapped single address' => ['::ffff:203.0.113.10'],
]);

it('refuses a key whose owner principal belongs to another user', function () {
    $owner = adoptedKeyOwner();
    $plainKey = adoptedPlainKey($owner);
    $otherPrincipalId = adoptedKeyOwner()->principal()->sole()->id;
    DB::table('api_keys')->update(['owner_principal_id' => $otherPrincipalId]);

    callAdoptedKey($plainKey)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
});

it('refuses a key whose owner principal has an unknown stored type, instead of failing with a 500', function () {
    $owner = adoptedKeyOwner();
    $plainKey = adoptedPlainKey($owner);
    // An import or repair can leave a value the enum does not know: the cast would throw on read.
    DB::table('principals')->where('id', $owner->principal()->sole()->id)->update(['type' => 'robot']);

    callAdoptedKey($plainKey)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
});

it('keeps the first use unstamped when its audit entry cannot be written, so the next use logs it', function () {
    $owner = adoptedKeyOwner();
    $plainKey = adoptedPlainKey($owner);
    $apiKey = ApiKey::query()->sole();
    $isAuditFailing = true;
    Activity::creating(function () use (&$isAuditFailing): void {
        if ($isAuditFailing) {
            throw new RuntimeException('audit store down');
        }
    });

    callAdoptedKey($plainKey)->assertOk();

    expect($apiKey->fresh()->last_used_at)->toBeNull()
        ->and(Activity::query()->where('event', 'api_key_first_used')->count())->toBe(0);

    $isAuditFailing = false;
    callAdoptedKey($plainKey)->assertOk();
    callAdoptedKey($plainKey)->assertOk();

    $firstUse = Activity::query()->where('event', 'api_key_first_used')->sole();

    expect($apiKey->fresh()->last_used_at)->not->toBeNull()
        ->and($firstUse->properties['api_key_id'])->toBe($apiKey->public_id);
});

it('rethrows first-use audit failures without QueryException bindings that hold the request IP', function () {
    $apiKey = ApiKey::factory()->create();
    $requestIp = '203.0.113.77';

    Activity::creating(function () use ($requestIp): void {
        throw new QueryException(
            DB::connection()->getName(),
            'insert into "activity_log" ("properties") values (?)',
            [$requestIp],
            new RuntimeException('activity_log insert refused'),
        );
    });

    try {
        app(RecordApiKeyUseAction::class)->execute($apiKey);
        expect(false)->toBeTrue('expected RuntimeException');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Failed to record API key first use in the activity log.')
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain($requestIp)
            ->and((string) $exception)->not->toContain($requestIp);
    }
});

it('rethrows usage stamp UPDATE failures without QueryException bindings that hold the request IP', function () {
    $apiKey = ApiKey::factory()->create();
    $requestIp = '203.0.113.88';

    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($requestIp): void {
        if (str_contains($query, 'api_keys') && str_contains(strtolower($query), 'update')) {
            throw new QueryException(
                DB::connection()->getName(),
                $query,
                array_values([...$bindings, $requestIp]),
                new RuntimeException('api_keys update refused'),
            );
        }
    });

    try {
        app(ApiKeyRepositoryContract::class)->recordUsage(
            $apiKey,
            $requestIp,
            null,
            now()->toDateTimeImmutable(),
        );
        expect(false)->toBeTrue('expected RuntimeException');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Failed to record API key usage.')
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->getMessage())->not->toContain($requestIp);
    }
});

it('logs a first use once even when two requests both saw the key unused', function () {
    $apiKey = ApiKey::factory()->create();
    $repository = app(ApiKeyRepositoryContract::class);
    $usedAt = now()->toDateTimeImmutable();

    // Both requests read last_used_at = null before either stamped it.
    $repository->recordUsage($apiKey, '203.0.113.10', null, $usedAt);
    $repository->recordUsage($apiKey, '203.0.113.11', null, $usedAt);

    expect(Activity::query()->where('event', 'api_key_first_used')->count())->toBe(1);
});

it('gives keys a UUIDv7 public id and puts it, not the row id, in the expiry bell', function () {
    $owner = adoptedKeyOwner();
    adoptedPlainKey($owner);
    $apiKey = ApiKey::query()->sole();
    $factoryKey = ApiKey::factory()->create();
    $bell = (new ApiKeyExpiringNotification($apiKey->public_id, new DateTimeImmutable('2026-12-01T09:00:00+00:00')))->toArray($owner);

    expect(Str::isUuid($apiKey->public_id, 7))->toBeTrue()
        ->and(Str::isUuid($factoryKey->public_id, 7))->toBeTrue()
        ->and($bell['api_key_id'])->toBe($apiKey->public_id);
});

it('writes the first-use entry inside the stamp transaction even when activity is buffered', function () {
    config(['activitylog.buffer.enabled' => true]);
    $plainKey = adoptedPlainKey(adoptedKeyOwner());

    callAdoptedKey($plainKey)->assertOk();

    // Written now, not left in the in-memory buffer that is only flushed after the response.
    expect(DB::table('activity_log')->where('event', 'api_key_first_used')->count())->toBe(1)
        ->and(config('activitylog.buffer.enabled'))->toBeTrue();
});

it('refuses a key whose stored policy has the wrong shape, instead of reading it as unrestricted', function (string $column, string $storedJson) {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    DB::table('api_keys')->update([$column => $storedJson]);

    $response = callAdoptedKey($plainKey);

    expect($response->status())->toBeIn([401, 403]);
})->with([
    'allowlist as an object' => ['ip_allowlist', '{}'],
    'allowlist as JSON null' => ['ip_allowlist', 'null'],
    'restrictions as an empty object' => ['restrictions', '{}'],
    'restrictions without a version' => ['restrictions', '{"request":{"methods":["GET"]}}'],
    'restrictions with a list for a section' => ['restrictions', '{"v":1,"request":[]}'],
    'scopes as an object' => ['scopes', '{"0":"projects:read"}'],
]);

it('names the required scope when the stored scopes do not decode', function () {
    $plainKey = adoptedPlainKey(adoptedKeyOwner());
    DB::table('api_keys')->update(['scopes' => '["projects:read"']);

    callAdoptedKey($plainKey)
        ->assertForbidden()
        ->assertJsonPath('error', 'insufficient_scope')
        ->assertJsonPath('scope', 'projects:read')
        ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="projects:read"');
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'MySQL and PostgreSQL refuse invalid JSON at the column; only SQLite can store it');
