<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use App\Services\Upgrade\LegacyAuditChainCheckpointService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Audit\Models\Activity;

/**
 * Develop-era seals keep content_hash without chain_position. After the rc.1 schema expand
 * those digests cannot verify; the upgrade clears them, checkpoints the old heads, and
 * reseals under the keyed package default so audit:verify passes without a table reset.
 */
beforeEach(function (): void {
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) {
        $joined = implode(' ', is_array($process->command) ? $process->command : [$process->command]);

        if (str_contains($joined, 'artisan config:clear')) {
            return Process::result("Configuration cache cleared successfully.\n");
        }

        if (str_contains($joined, 'rev-parse --is-inside-work-tree')) {
            return Process::result("true\n");
        }

        if (str_contains($joined, 'status --porcelain')) {
            return Process::result('');
        }

        throw new RuntimeException('Unexpected process (legacy audit checkpoint fake): '.$joined);
    });
});

it('reseals incomplete legacy seals under the keyed chain and verifies', function (): void {
    expect(config('audit.chain.keyed'))->toBeTrue();

    $publicId = (string) Str::uuid();
    $legacyHash = 'sha256:v1:'.str_repeat('ab', 32);

    DB::table('activity_log')->insert([
        'log_name' => 'default',
        'description' => 'pre-rc.1 sealed row',
        'event' => 'created',
        'public_id' => $publicId,
        'schema_version' => Activity::currentSchemaVersion(),
        'chain_key' => null,
        'content_hash' => $legacyHash,
        'previous_hash' => null,
        'chain_position' => null,
        'personal_digest' => 'sha256:v1:'.str_repeat('cd', 32),
        'personal_salt' => str_repeat('ef', 16),
        'is_erasure_record' => false,
        'created_at' => now('UTC')->subHour(),
        'updated_at' => now('UTC')->subHour(),
    ]);

    $service = app(LegacyAuditChainCheckpointService::class);
    $heads = $service->captureHeads();

    expect($heads)->toHaveCount(1)
        ->and($heads[0]['public_id'])->toBe($publicId)
        ->and($heads[0]['content_hash'])->toBe($legacyHash);

    $service->finishAfterSchemaExpand($heads);

    $row = DB::table('activity_log')->where('public_id', $publicId)->first();

    expect($row->content_hash)->not->toBeNull()
        ->and($row->content_hash)->not->toBe($legacyHash)
        ->and($row->chain_position)->toBe(1)
        ->and(str_starts_with((string) $row->content_hash, 'hmac-sha256:v1:'))->toBeTrue();

    expect(DB::table('activity_log')
        ->where('log_name', LegacyAuditChainCheckpointService::CHECKPOINT_LOG_NAME)
        ->where('event', LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->exists())->toBeTrue();

    $this->artisan('audit:verify')->assertSuccessful();
});

it('skips a second checkpoint when the upgrade step is re-run', function (): void {
    activity(LegacyAuditChainCheckpointService::CHECKPOINT_LOG_NAME)
        ->event(LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->withProperties(['source' => 'upgrade', 'cleared_sealed_rows' => 0, 'legacy_heads' => []])
        ->log('already recorded');

    // Older than the seal delay so a no-op finish still seals nothing new and verifies.
    DB::table('activity_log')
        ->where('event', LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->update([
            'created_at' => now('UTC')->subHour(),
            'updated_at' => now('UTC')->subHour(),
        ]);

    app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([
        [
            'chain_key' => null,
            'public_id' => 'already-recorded',
            'content_hash' => 'sha256:v1:'.str_repeat('11', 32),
        ],
    ]);

    expect(DB::table('activity_log')
        ->where('event', LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->count())->toBe(1);
});

it('is a no-op when there are no incomplete seals to capture', function (): void {
    $service = app(LegacyAuditChainCheckpointService::class);

    expect($service->captureHeads())->toBe([])
        ->and($service->clearIncompleteSeals())->toBe(0);

    $service->finishAfterSchemaExpand([]);
});

it('throws when audit:seal fails during the checkpoint', function (): void {
    Artisan::partialMock()
        ->shouldReceive('call')
        ->once()
        ->with('audit:seal')
        ->andReturn(1);
    Artisan::partialMock()
        ->shouldReceive('output')
        ->once()
        ->andReturn("seal failed\n");

    expect(fn () => app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([]))
        ->toThrow(RuntimeException::class, 'seal failed');
});

it('fails when audit:verify reports reviews with an exit code other than 1 or 2', function (): void {
    $reviews = '{"breaks":{},"reviews":{"instance":[{"organisation_id":null,"first_position":2,"last_position":2,"predates_retention_floors":false}]}}';
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:seal')->andReturn(0);
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:verify', ['--json' => true])->andReturn(3);
    Artisan::partialMock()->shouldReceive('output')->andReturn($reviews);

    expect(fn () => app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([]))
        ->toThrow(RuntimeException::class, 'exited 3');
});

it('returns only the pending chain initialisations when audit:verify exits 2', function (): void {
    $report = '{"breaks":{},"reviews":{},"initialisations":{"instance":[{"organisation_id":null,"sequence":1,"created_at":"2026-12-31T12:00:00Z","is_acknowledged":false},{"organisation_id":null,"sequence":2,"created_at":"2026-12-30T12:00:00Z","is_acknowledged":true}]}}';
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:seal')->andReturn(0);
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:verify', ['--json' => true])->andReturn(2);
    Artisan::partialMock()->shouldReceive('output')->andReturn($report);

    expect(app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([]))->toBe([
        'reviews' => [],
        'initialisations' => ['instance' => [['organisation_id' => null, 'sequence' => 1, 'created_at' => '2026-12-31T12:00:00Z']]],
    ]);
});

it('still fails when audit:verify exits 2 without a pending initialisation', function (): void {
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:seal')->andReturn(0);
    Artisan::partialMock()->shouldReceive('call')->once()->with('audit:verify', ['--json' => true])->andReturn(2);
    Artisan::partialMock()->shouldReceive('output')->andReturn('{"breaks":{},"reviews":{},"initialisations":{}}');

    expect(fn () => app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([]))->toThrow(RuntimeException::class);
});

it('throws a default message when audit:seal fails with empty output', function (): void {
    Artisan::partialMock()
        ->shouldReceive('call')
        ->once()
        ->with('audit:seal')
        ->andReturn(1);
    Artisan::partialMock()
        ->shouldReceive('output')
        ->once()
        ->andReturn('');

    expect(fn () => app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([]))
        ->toThrow(RuntimeException::class, 'audit:seal failed during the legacy chain checkpoint.');
});

it('keeps one head per chain when several incomplete seals share a chain_key', function (): void {
    $older = (string) Str::uuid();
    $newer = (string) Str::uuid();

    foreach ([$older, $newer] as $index => $publicId) {
        DB::table('activity_log')->insert([
            'log_name' => 'default',
            'description' => 'shared chain '.$index,
            'event' => 'created',
            'public_id' => $publicId,
            'schema_version' => Activity::currentSchemaVersion(),
            'chain_key' => 'org-a',
            'content_hash' => 'sha256:v1:'.str_repeat((string) $index, 64),
            'previous_hash' => null,
            'chain_position' => null,
            'is_erasure_record' => false,
            'created_at' => now('UTC')->subHours(2 - $index),
            'updated_at' => now('UTC')->subHours(2 - $index),
        ]);
    }

    $heads = app(LegacyAuditChainCheckpointService::class)->captureHeads();

    expect($heads)->toHaveCount(1)
        ->and($heads[0]['public_id'])->toBe($newer)
        ->and($heads[0]['chain_key'])->toBe('org-a');
});

it('runs the reseal step from excubia:upgrade', function (): void {
    // audit:check requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Resealing the audit chain after the legacy checkpoint')
        ->assertSuccessful();
});

it('writes the checkpoint on migrate alone so a migrate-only upgrade keeps the heads', function (): void {
    $publicId = (string) Str::uuid();
    $legacyHash = 'sha256:v1:'.str_repeat('aa', 32);

    DB::table('activity_log')->insert([
        'log_name' => 'default',
        'description' => 'pre-rc.1 sealed row for migrate-only',
        'event' => 'created',
        'public_id' => $publicId,
        'schema_version' => Activity::currentSchemaVersion(),
        'chain_key' => null,
        'content_hash' => $legacyHash,
        'previous_hash' => null,
        'chain_position' => null,
        'is_erasure_record' => false,
        'created_at' => now('UTC')->subHour(),
        'updated_at' => now('UTC')->subHour(),
    ]);

    // Same path as database/migrations/2026_12_14_190000_align_package_schemas_for_rc1.php.
    app(LegacyAuditChainCheckpointService::class)->checkpointAndClearIncompleteSeals();

    $checkpoint = DB::table('activity_log')
        ->where('log_name', LegacyAuditChainCheckpointService::CHECKPOINT_LOG_NAME)
        ->where('event', LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->first();

    expect($checkpoint)->not->toBeNull();

    $properties = json_decode((string) $checkpoint->properties, true);
    expect($properties['source'])->toBe('migrate')
        ->and($properties['cleared_sealed_rows'])->toBe(1)
        ->and($properties['legacy_heads'])->toHaveCount(1)
        ->and($properties['legacy_heads'][0]['public_id'])->toBe($publicId)
        ->and($properties['legacy_heads'][0]['content_hash'])->toBe($legacyHash);

    expect(DB::table('activity_log')->where('public_id', $publicId)->value('content_hash'))->toBeNull();

    // Docker / entrypoint: migrate already ran; upgrade --no-migrate only reseals.
    app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand();

    expect(DB::table('activity_log')
        ->where('event', LegacyAuditChainCheckpointService::CHECKPOINT_EVENT)
        ->count())->toBe(1)
        ->and(DB::table('activity_log')->where('public_id', $publicId)->value('content_hash'))->not->toBeNull();
});

it('returns no heads when the content_hash column is missing', function (): void {
    Schema::shouldReceive('hasTable')->with('activity_log')->andReturn(true);
    Schema::shouldReceive('hasColumn')->with('activity_log', 'content_hash')->andReturn(false);

    expect(app(LegacyAuditChainCheckpointService::class)->captureHeads())->toBe([]);
});

it('skips finish when the activity_log table is missing', function (): void {
    Schema::shouldReceive('hasTable')->with('activity_log')->andReturn(false);

    app(LegacyAuditChainCheckpointService::class)->finishAfterSchemaExpand([
        [
            'chain_key' => null,
            'public_id' => 'unused',
            'content_hash' => 'sha256:v1:'.str_repeat('22', 32),
        ],
    ]);

    expect(true)->toBeTrue();
});

it('skips clearing seals when chain_position is absent', function (): void {
    Schema::shouldReceive('hasColumn')
        ->with('activity_log', 'chain_position')
        ->andReturn(false);

    expect(app(LegacyAuditChainCheckpointService::class)->clearIncompleteSeals())->toBe(0);
});

it('fails excubia:upgrade when the legacy checkpoint throws', function (): void {
    $checkpoint = Mockery::mock(LegacyAuditChainCheckpointService::class);
    $checkpoint->shouldReceive('finishAfterSchemaExpand')
        ->once()
        ->andThrow(new RuntimeException('checkpoint seal refused'));
    $this->app->instance(LegacyAuditChainCheckpointService::class, $checkpoint);

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('checkpoint seal refused')
        ->assertFailed();
});
