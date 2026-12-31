<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Qiick\Audit\Audit;
use Qiick\Outbound\Models\WebhookEndpoint;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * F35 always clears configuration through a Process child (`config:clear`), even when no cache
 * file was present. Plain upgrades also ask git whether the tree is dirty. Tests that replace
 * Process::fake (git sync, cache-worker) must allow those steps themselves.
 */
beforeEach(function (): void {
    // audit:check requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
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

        throw new RuntimeException('Unexpected process (default upgrade fake): '.$joined);
    });
});

it('registers excubia:upgrade', function () {
    expect(Artisan::all())->toHaveKey('excubia:upgrade');
});

it('refuses production without --force', function () {
    $this->app['env'] = 'production';

    $this->artisan(UpgradeCommand::class)
        ->expectsOutputToContain('Refusing to run in production without --force.')
        ->assertFailed();
});

it('runs on production with --force', function () {
    $this->app['env'] = 'production';

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Automated subset done')
        ->assertSuccessful();
});

it('syncs the permissions and the system project, and restarts the workers', function () {
    Permission::query()->delete();

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('db:seed --class=PermissionSeeder')
        ->assertSuccessful();

    expect(Permission::query()->count())->toBe(count(PermissionEnum::cases()))
        ->and(Project::query()->where('is_system', true)->count())->toBe(1)
        ->and(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});

it('runs the qiick package checks', function () {
    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Running access:check')
        ->expectsOutputToContain('Running api-keys:check')
        ->expectsOutputToContain('Running oidc:check')
        ->expectsOutputToContain('Running http-basics:check')
        ->expectsOutputToContain('Running audit:check')
        ->expectsOutputToContain('Running settings:check')
        ->expectsOutputToContain('AI conversation tables are available.')
        ->expectsOutputToContain('Running mcp-oauth:check')
        ->expectsOutputToContain('Running outbound:check')
        ->assertSuccessful();
});

it('finishes the upgrade after a purge of the previous audit release and prints the review of its gap', function (): void {
    foreach (range(1, 5) as $index) {
        activity()->log("purge history {$index}");
    }
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    // The previous release: no retention evidence, and its purge removed a sealed row without a receipt.
    Schema::drop('audit_chain_evidence');
    Schema::table('activity_log', fn (Blueprint $table) => $table->dropColumn('retention_digest'));
    $purgedPosition = DB::table('activity_log')->whereNull('organisation_id')->where('description', 'purge history 2')->value('chain_position');
    DB::table('activity_log')->where('description', 'purge history 2')->delete();
    (require base_path('vendor/qiick/laravel-audit/database/migrations/2026_12_27_000000_create_audit_chain_evidence_table.php'))->up();

    // Artisan::call, not $this->artisan(): a command under test hides the output of the commands it calls.
    $upgradeOutput = new BufferedOutput;
    expect(Artisan::call(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true], $upgradeOutput))->toBe(0);
    expect($upgradeOutput->fetch())->toContain('Automated subset done')
        ->toContain("chain instance: seal positions {$purgedPosition}-{$purgedPosition}")
        ->toContain("acknowledgeHistoricalGaps(null, [{$purgedPosition}], '', App\\Models\\User::findOrFail(''));")
        ->toContain("acknowledgeChainInitialisation(null, 1, '', App\\Models\\User::findOrFail(''));");

    $this->artisan('audit:verify')->assertFailed();
    Artisan::call('audit:verify', ['--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['breaks'])->toBe([])
        ->and($report['reviews']['instance'][0]['first_position'])->toBe($purgedPosition);

    // The printed command, with only the reviewer filled in, is refused until a reason is written.
    $reviewer = User::factory()->create();
    expect(fn () => Audit::acknowledgeHistoricalGaps(null, [$purgedPosition], '', $reviewer))->toThrow(InvalidArgumentException::class);
    $this->artisan('audit:verify')->assertFailed();

    $reason = 'Purged by the previous retention job; matches the snapshot taken before the upgrade.';
    Audit::acknowledgeHistoricalGaps(null, [$purgedPosition], $reason, $reviewer);

    $acknowledgement = DB::table('activity_log')->where('event', 'historical-gaps-acknowledged')->sole();
    expect(json_decode($acknowledgement->properties, true, flags: JSON_THROW_ON_ERROR)['reason'])->toBe($reason)
        ->and((string) $acknowledgement->causer_id)->toBe((string) $reviewer->getKey())
        ->and($acknowledgement->causer_type)->toBe($reviewer->getMorphClass());
    // laravel-audit rc.17: the evidence migration's initialisation of each chain awaits its own review.
    $this->artisan('audit:verify')->assertExitCode(2);
    acknowledgeTestChainInitialisations($reason, $reviewer);
    $this->artisan('audit:verify')->assertSuccessful();
});

it('upgrades sealed audit rows of the previous release without changing them', function (): void {
    foreach (range(1, 5) as $index) {
        activity()->log("retained {$index}");
    }
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    // The previous release: sealed rows, without retention evidence or its migration.
    Schema::drop('audit_chain_evidence');
    Schema::table('activity_log', fn (Blueprint $table) => $table->dropColumn('retention_digest'));
    DB::table('migrations')->where('migration', '2026_12_27_000000_create_audit_chain_evidence_table')->delete();
    $before = DB::table('activity_log')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    expect(collect($before)->whereNotNull('content_hash'))->not->toBeEmpty();

    // Artisan::call, not $this->artisan(): a command under test hides the output of the commands it calls.
    $upgradeOutput = new BufferedOutput;
    expect(Artisan::call(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true], $upgradeOutput))->toBe(0);
    expect($upgradeOutput->fetch())->toContain('Automated subset done')
        ->not->toContain('historical gaps that await review')
        ->toContain("acknowledgeChainInitialisation(null, 1, '', App\\Models\\User::findOrFail(''));");

    $after = DB::table('activity_log')->whereIn('id', array_column($before, 'id'))->orderBy('id')->get()
        ->map(fn (object $row): array => array_diff_key((array) $row, ['retention_digest' => true]))->all();
    expect($after)->toBe($before)
        ->and(DB::table('activity_log')->whereNotNull('content_hash')->whereNull('retention_digest')->exists())->toBeFalse()
        ->and(DB::table('audit_chain_evidence')->exists())->toBeTrue()
        ->and(DB::table('migrations')->where('migration', '2026_12_27_000000_create_audit_chain_evidence_table')->exists())->toBeTrue();
    expect(Artisan::call('audit:verify', ['--json' => true]))->toBe(2);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report)->toMatchArray(['historical_gaps' => 0, 'breaks' => [], 'reviews' => []])
        ->and($report['initialisations'])->not->toBeEmpty();

    acknowledgeTestChainInitialisations('Compared with the backup taken before the upgrade.', User::factory()->create());
    $this->artisan('audit:verify')->assertSuccessful();
});

it('still fails the upgrade when the audit chain has a break', function (): void {
    activity()->log('tampered');
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    DB::table('activity_log')->where('description', 'tampered')->update(['description' => 'changed']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('personal data changed after the row was sealed')
        ->doesntExpectOutputToContain('Automated subset done')
        ->assertFailed();
});

/** The operator step the upgrade prints: one reviewed acknowledgement per pending chain initialisation. */
function acknowledgeTestChainInitialisations(string $reason, User $reviewer): void
{
    Artisan::call('audit:verify', ['--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    foreach ($report['initialisations'] as $records) {
        foreach ($records as $record) {
            if (! $record['is_acknowledged']) {
                Audit::acknowledgeChainInitialisation($record['organisation_id'], $record['sequence'], $reason, $reviewer);
            }
        }
    }
}

/** @param array<string, string> $headers */
function storeLegacyWebhookHeaders(WebhookEndpoint $endpoint, array $headers): string
{
    $keyId = substr(hash_hmac('sha256', 'qiick-outbound-key-id', Crypt::getKey()), 0, 16);
    $legacyHeaders = implode(':', ['v1', strtolower(config('app.cipher')), $keyId, Crypt::encryptString(json_encode($headers, JSON_THROW_ON_ERROR))]);

    DB::table('webhook_endpoints')->where('id', $endpoint->getKey())->update(['headers' => $legacyHeaders]);

    return $legacyHeaders;
}

it('converts rc.5 webhook headers once and refuses legacy headers on the next upgrade', function (): void {
    // Both markers are absent when the migrations first encounter old encrypted rows.
    DB::table('upgrade_steps')->where('name', 'outbound-row-bound-encryption')->delete();
    DB::table('webhook_encryption_conversions')->delete();
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/excubia']);
    $headers = ['Authorization' => 'Bearer webhook-fixture'];
    $legacyHeaders = storeLegacyWebhookHeaders($endpoint, $headers);
    $options = ['--force' => true, '--no-migrate' => true, '--no-permissions' => true];

    $this->artisan(UpgradeCommand::class, $options)
        ->expectsOutputToContain('Running outbound:reencrypt')
        ->expectsOutputToContain('Running outbound:check')
        ->assertSuccessful();

    $this->assertDatabaseHas('upgrade_steps', ['name' => 'outbound-row-bound-encryption']);
    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($endpoint->refresh()->headers)->toBe($headers)
        ->and($endpoint->getRawOriginal('headers'))->not->toBe($legacyHeaders);

    $this->assertDatabaseHas('webhook_encryption_conversions', ['format' => 'v2']);
    $unexpectedHeaders = storeLegacyWebhookHeaders($endpoint, ['Authorization' => 'Bearer stale-fixture']);

    $this->artisan(UpgradeCommand::class, $options)
        ->expectsOutputToContain('refused because this database already completed its conversion')
        ->assertFailed();

    $this->assertDatabaseHas('upgrade_steps', ['name' => 'outbound-row-bound-encryption']);
    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($endpoint->refresh()->getRawOriginal('headers'))->toBe($unexpectedHeaders);
});

it('rolls back valid webhook rows and the upgrade marker when another row cannot be converted', function (): void {
    DB::table('upgrade_steps')->where('name', 'outbound-row-bound-encryption')->delete();
    DB::table('webhook_encryption_conversions')->delete();
    $valid = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/excubia']);
    $invalid = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/invalid']);
    $legacyHeaders = storeLegacyWebhookHeaders($valid, ['Authorization' => 'Bearer webhook-fixture']);
    DB::table('webhook_endpoints')->where('id', $invalid->getKey())->update(['headers' => 'unreadable']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Running mcp-oauth:check')
        ->expectsOutputToContain('Running outbound:reencrypt')
        ->doesntExpectOutputToContain('Running outbound:check')
        ->assertFailed();

    $this->assertDatabaseMissing('upgrade_steps', ['name' => 'outbound-row-bound-encryption']);
    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and(Cache::get('illuminate:queue:restart'))->toBeNull()
        ->and($valid->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders)
        ->and($invalid->refresh()->getRawOriginal('headers'))->toBe('unreadable');
});

it('rolls back the webhook cutover when outbound validation fails', function (): void {
    DB::table('upgrade_steps')->where('name', 'outbound-row-bound-encryption')->delete();
    DB::table('webhook_encryption_conversions')->delete();
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/excubia']);
    $legacyHeaders = storeLegacyWebhookHeaders($endpoint, ['Authorization' => 'Bearer webhook-fixture']);
    config(['outbound.webhooks.scope_column' => 'missing_scope']);

    $this->artisan('excubia:upgrade-outbound')
        ->expectsOutputToContain('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->expectsOutputToContain('The legacy conversion did not complete')
        ->assertFailed();

    $this->assertDatabaseMissing('upgrade_steps', ['name' => 'outbound-row-bound-encryption']);
    $this->assertDatabaseMissing('webhook_encryption_conversions', ['format' => 'v2']);
    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($endpoint->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders);
});

it('rejects legacy webhook headers on a fresh install and refuses persistent legacy configuration', function (): void {
    $this->assertDatabaseHas('upgrade_steps', ['name' => 'outbound-row-bound-encryption']);
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.example.com/excubia']);
    $legacyHeaders = storeLegacyWebhookHeaders($endpoint, ['Authorization' => 'Bearer stale-fixture']);

    $this->artisan('excubia:upgrade-outbound')
        ->expectsOutputToContain('refused because this database already completed its conversion')
        ->assertFailed();

    config(['outbound.encryption.should_accept_legacy' => true]);
    $this->artisan('excubia:upgrade-outbound')
        ->expectsOutputToContain('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION')
        ->assertFailed();

    expect($endpoint->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders);
});

it('warns when an https site trusts no proxy, so HSTS would never be sent', function () {
    config(['app.url' => 'https://excubia.example', 'excubia.trusted_proxies' => null, 'http-basics.security.hsts.max_age_seconds' => 31536000]);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('TRUSTED_PROXIES is empty')
        ->assertSuccessful();

    config(['excubia.trusted_proxies' => '10.0.0.0/8']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRUSTED_PROXIES is empty')
        ->assertSuccessful();

    config(['excubia.trusted_proxies' => null, 'http-basics.security.hsts.max_age_seconds' => 0]);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRUSTED_PROXIES is empty')
        ->assertSuccessful();
});

/**
 * As when the process booted from bootstrap/cache/config.php. Child Artisan steps
 * (config:clear and the fresh upgrade worker) are faked so the test never touches disk caches.
 *
 * @return ArrayObject<int, string>
 */
function bootedFromCachedConfiguration(): ArrayObject
{
    app()->instance('config_loaded_from_cache', true);
    $commands = new ArrayObject;
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($commands) {
        $commands->append(implode(' ', array_slice((array) $process->command, 1)));

        return Process::result('ok');
    });

    return $commands;
}

it('clears a boot-time configuration cache and finishes the upgrade in a fresh process', function () {
    $commands = bootedFromCachedConfiguration();

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('cached at the start of this upgrade')
        ->expectsOutputToContain('Running config:clear')
        ->expectsOutputToContain('Running excubia:upgrade')
        ->assertSuccessful();

    $artisanCommands = array_values(array_filter(
        $commands->getArrayCopy(),
        fn (string $command): bool => str_starts_with($command, 'artisan '),
    ));

    // Process APP_ENV=testing is forwarded as --env=testing (F35: CLI/process target only).
    expect($artisanCommands)->toBe([
        'artisan config:clear --no-interaction --env=testing',
        'artisan excubia:upgrade --no-interaction --env=testing --force --no-permissions',
    ]);
});

it('tells the operator how to rerun the upgrade when a real signal stops a child step', function (string $environment, string $expectedRerun) {
    // A real process, not the file's fake: the signal has to reach Symfony Process.
    Process::swap(new ProcessFactory);
    $previousEnvironment = $_ENV['APP_ENV'] ?? null;
    $_ENV['APP_ENV'] = $environment;
    $command = app(UpgradeCommand::class);
    $command->setLaravel(app());
    $output = new BufferedOutput;
    $command->setInput(new ArrayInput(['--force' => true, '--no-permissions' => true], $command->getDefinition()));
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
    $runChildStep = new ReflectionMethod($command, 'runChildArtisanStep');

    // A real child that SIGTERM stops, as a deploy timeout or an operator would.
    try {
        $exitCode = $runChildStep->invoke($command, 'excubia:upgrade', ['sh', '-c', 'echo "Running migrate --force…"; kill -TERM $$; sleep 5']);
    } finally {
        $_ENV['APP_ENV'] = $previousEnvironment;
    }

    expect($exitCode)->toBe(143)
        ->and($output->fetch())->toContain('Running migrate --force…')
        ->toContain('excubia:upgrade exited 143.')
        ->toContain('stopped by signal 15')
        ->toContain($expectedRerun);
})->with([
    'a plain environment' => ['testing', 'php artisan excubia:upgrade --no-interaction --env=testing --force --no-permissions'],
    // Quoted, so the copied command keeps it as one argument.
    'an environment with a space' => ['staging eu', "php artisan excubia:upgrade --no-interaction '--env=staging eu' --force --no-permissions"],
]);

it('reports a failed fresh-process rerun as a failed upgrade and never calls config:cache', function () {
    app()->instance('config_loaded_from_cache', true);
    $commands = new ArrayObject;
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($commands) {
        $commands->append(implode(' ', array_slice((array) $process->command, 1)));
        $joined = implode(' ', (array) $process->command);

        if (str_contains($joined, 'excubia:upgrade')) {
            return Process::result('Running access:check…', 'hashing.driver must be argon2id', exitCode: 1);
        }

        return Process::result('ok');
    });

    // The worker's output reaches the deploy log, or a failed deploy shows only the exit code.
    $this->artisan(UpgradeCommand::class, ['--force' => true])
        ->expectsOutputToContain('Running access:check…')
        ->expectsOutputToContain('hashing.driver must be argon2id')
        ->expectsOutputToContain('excubia:upgrade exited 1.')
        ->assertFailed();

    expect(implode("\n", $commands->getArrayCopy()))->not->toContain('config:cache')
        ->and(implode("\n", $commands->getArrayCopy()))->not->toContain('optimize');
});

it('never rebuilds config:cache during a normal upgrade', function () {
    $optimizeRuns = new ArrayObject;
    Artisan::command('optimize', fn () => $optimizeRuns->append('optimize'));
    Artisan::command('config:cache', fn () => $optimizeRuns->append('config:cache'));

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('cached at the start of this upgrade')
        ->expectsOutputToContain('Running access:check')
        ->assertSuccessful();

    expect($optimizeRuns->getArrayCopy())->toBe([]);
});

it('wires handle() as clear-first then steps then queue:restart without a cache rebuild', function () {
    $path = (new ReflectionClass(UpgradeCommand::class))->getFileName();
    expect($path)->not->toBeFalse();
    $source = (string) file_get_contents((string) $path);
    $marker = 'public function handle(): int';
    $start = strpos($source, $marker);
    expect($start)->not->toBeFalse();
    $brace = strpos($source, '{', $start);
    expect($brace)->not->toBeFalse();
    $depth = 0;
    $end = null;

    for ($offset = $brace; $offset < strlen($source); $offset++) {
        $character = $source[$offset];

        if ($character === '{') {
            $depth++;
        } elseif ($character === '}') {
            $depth--;

            if ($depth === 0) {
                $end = $offset;
                break;
            }
        }
    }

    expect($end)->not->toBeNull();
    $handleBody = substr($source, $brace + 1, $end - $brace - 1);

    expect(UpgradeCacheWorkflow::validateHandleWiring($handleBody))->toBe([]);
});

it('stops when a qiick package check fails', function () {
    // A mixed super-admin is one of the states access:check refuses.
    $this->seed(PermissionSeeder::class);
    insertMixedSuperAdminTestRoles(User::factory()->create(), RoleEnum::Reader->value);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('Automated subset done')
        ->assertFailed();
});

it('refuses --dry-run without --sync-upstream', function () {
    $this->artisan(UpgradeCommand::class, [
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('--dry-run requires --sync-upstream')
        ->assertFailed();
});

it('refuses --sync-upstream when not a git repository', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result(output: "false\n", exitCode: 128),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('not a git repository')
        ->assertFailed();
});

it('refuses --sync-upstream on dirty tree without --force', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(" M app/Foo.php\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Git working tree is dirty')
        ->assertFailed();
});

it('dry-runs --sync-upstream and lists changing files without merging', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("def456\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\nA\tapp/New.php\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('2 file(s) would change')
        ->expectsOutputToContain('Dry-run only')
        ->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process) => implode(' ', gitArgs($process)) === 'merge --no-edit v1.0.0', 0);
});

it('applies --sync-upstream merge with --yes then continues upgrade subset', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\n"),
        'remote add upstream https://github.com/qiick-io/excubia-app.git' => Process::result(''),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("def456\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result("Merge made\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Synced from upstream tag v1.0.0')
        ->expectsOutputToContain('Automated subset done')
        ->doesntExpectOutputToContain('shares no history with upstream')
        ->assertSuccessful();

    // Histories already linked (a clone, or a second sync): no -s ours merge.
    Process::assertRanTimes(fn (PendingProcess $process) => in_array('ours', gitArgs($process), true), 0);
});

it('aborts apply when confirm is declined', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("def456\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsConfirmation('1 files will be overwritten / changed — proceed with caution?', 'no')
        ->expectsOutputToContain('Aborted')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => implode(' ', gitArgs($process)) === 'merge --no-edit v1.0.0', 0);
});

it('fails clearly when merge conflicts', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("def456\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(
            output: "CONFLICT (content): Merge conflict in README.md\n",
            errorOutput: "Automatic merge failed; fix conflicts and then commit the result.\n",
            exitCode: 1,
        ),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Merge failed')
        ->assertFailed();
});

/**
 * The git calls of a first sync from v1.0.0 to v1.1.0 on a create-project install: no merge base.
 *
 * @return array<string, ProcessResult>
 */
function unrelatedHistoryGit(): array
{
    return [
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.1.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.1.0' => Process::result(exitCode: 1),
        'rev-parse --verify --quiet refs/tags/v1.0.0' => Process::result("fed789\n"),
        'diff --name-status v1.0.0 v1.1.0' => Process::result("M\tREADME.md\nA\tapp/New.php\n"),
        'merge -s ours --allow-unrelated-histories -m chore: link upstream history at v1.0.0 v1.0.0' => Process::result(''),
        'merge --no-edit v1.1.0' => Process::result("Merge made\n"),
    ];
}

it('links the histories at the installed release on the first sync of a create-project install, then merges', function () {
    installedVersion('1.0.0');
    $calls = fakeGit(unrelatedHistoryGit());

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('This repository shares no history with upstream (typical after composer create-project).')
        ->expectsOutputToContain('First linking the histories at the installed version, without changing any file:')
        ->expectsOutputToContain('git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at v1.0.0" v1.0.0')
        ->expectsOutputToContain('2 file(s) would change relative to v1.1.0')
        ->expectsOutputToContain('Linked upstream history at v1.0.0.')
        ->expectsOutputToContain('Synced from upstream tag v1.1.0')
        ->assertSuccessful();

    $merges = array_values(array_filter($calls->getArrayCopy(), fn (string $call) => str_starts_with($call, 'merge ')));

    expect($merges)->toBe([
        'merge -s ours --allow-unrelated-histories -m chore: link upstream history at v1.0.0 v1.0.0',
        'merge --no-edit v1.1.0',
    ]);
});

it('dry-runs the first sync: shows the link step and the files the merge changes, runs neither', function () {
    installedVersion('1.0.0');
    fakeGit(unrelatedHistoryGit());

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Would first link the histories at the installed version, without changing any file:')
        ->expectsOutputToContain('git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at v1.0.0" v1.0.0')
        ->expectsOutputToContain('2 file(s) would change relative to v1.1.0')
        ->expectsOutputToContain('Dry-run only — no merge, no migrate.')
        ->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process) => (gitArgs($process)[0] ?? null) === 'merge', 0);
});

it('stops before merging when the installed version has no upstream tag', function () {
    installedVersion('1.0.0');
    fakeGit(array_merge(unrelatedHistoryGit(), [
        'rev-parse --verify --quiet refs/tags/v1.0.0' => Process::result(exitCode: 1),
    ]));

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('This repository shares no history with upstream, and the installed version (1.0.0) has no matching tag v1.0.0.')
        ->expectsOutputToContain('git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at vA.B.C" vA.B.C')
        ->expectsOutputToContain('Or start from a clone of https://github.com/qiick-io/excubia-app.git at a release tag.')
        ->doesntExpectOutputToContain('Automated subset done')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => in_array(gitArgs($process)[0] ?? null, ['merge', 'diff'], true), 0);
});

it('stops before merging when the installed version cannot be read', function () {
    installedVersion(null);
    fakeGit(array_merge(unrelatedHistoryGit(), [
        'rev-parse --verify --quiet refs/tags/vdev' => Process::result(exitCode: 1),
    ]));

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('the installed version (dev) has no matching tag vdev')
        ->expectsOutputToContain('git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at vA.B.C" vA.B.C')
        ->expectsOutputToContain('Or start from a clone of')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => in_array(gitArgs($process)[0] ?? null, ['merge', 'diff'], true), 0);
});

it('stops on a merge-base error other than "no shared history"', function () {
    installedVersion('1.0.0');
    fakeGit(array_merge(unrelatedHistoryGit(), [
        'merge-base HEAD v1.1.0' => Process::result(errorOutput: "fatal: bad object HEAD\n", exitCode: 128),
    ]));

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('Could not compute the merge base of HEAD and v1.1.0: fatal: bad object HEAD')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => in_array(gitArgs($process)[0] ?? null, ['merge', 'diff'], true), 0);
});

it('stops when linking the histories fails', function () {
    installedVersion('1.0.0');
    fakeGit(array_merge(unrelatedHistoryGit(), [
        'merge -s ours --allow-unrelated-histories -m chore: link upstream history at v1.0.0 v1.0.0' => Process::result(errorOutput: "fatal: boom\n", exitCode: 128),
    ]));

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.1.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Could not link the upstream history at v1.0.0: fatal: boom')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => implode(' ', gitArgs($process)) === 'merge --no-edit v1.1.0', 0);
});

/**
 * Points the app at a copy of composer.json with this `version` (null: none, as on `develop`),
 * the source of the installed version.
 */
function installedVersion(?string $version): void
{
    $directory = sys_get_temp_dir().'/excubia-upgrade-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $composer = ['name' => 'qiick/excubia-app'] + ($version === null ? [] : ['version' => $version]);
    file_put_contents($directory.'/composer.json', json_encode($composer));
    app()->setBasePath($directory);

    test()->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
}

/**
 * @param  array<string, ProcessResult>  $map
 * @return ArrayObject<int, string> the git calls, in order
 */
function fakeGit(array $map): ArrayObject
{
    $calls = new ArrayObject;

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($map, $calls) {
        $joined = implode(' ', is_array($process->command) ? $process->command : [$process->command]);

        // After --sync-upstream the upgrade continues and F35 runs config:clear in a child.
        if (str_contains($joined, 'artisan config:clear')) {
            return Process::result("Configuration cache cleared successfully.\n");
        }

        $key = implode(' ', gitArgs($process));
        $calls[] = $key;

        if (! array_key_exists($key, $map)) {
            throw new RuntimeException('Unexpected git invocation: git '.$key);
        }

        return $map[$key];
    });

    return $calls;
}

/**
 * @return list<string>
 */
function gitArgs(PendingProcess $process): array
{
    $command = $process->command;

    if (is_string($command)) {
        $parts = preg_split('/\s+/', trim($command)) ?: [];

        if (($parts[0] ?? null) !== 'git') {
            return [];
        }

        return array_values(array_slice($parts, 1));
    }

    if (($command[0] ?? null) !== 'git') {
        return [];
    }

    return array_values(array_slice($command, 1));
}

it('refuses to migrate when the pre-adoption settings table still has rows', function () {
    Schema::dropIfExists('settings_write_locks');
    Schema::dropIfExists('settings');
    Schema::create('settings', function (Blueprint $table): void {
        $table->id();
        $table->string('scope', 32);
        $table->string('scope_id', 36);
        $table->string('group', 64);
        $table->string('key', 191);
        $table->json('value')->nullable();
        $table->timestamps();
    });
    DB::table('settings')->insert([
        'scope' => 'instance',
        'scope_id' => '',
        'group' => 'app',
        'key' => 'oidc_enabled',
        'value' => json_encode(true),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('reshapes the settings table')
        ->expectsOutputToContain('fresh empty database')
        ->assertFailed();
});

it('removes legacy branding files and references from configured and original disks during upgrade', function (): void {
    config(['excubia.files_disk' => 's3']);
    $public = Storage::fake('public');
    $local = Storage::fake('local');
    $configured = Storage::fake('s3');
    $projectSvg = 'project-logos/project.svg';
    $projectRaster = 'project-logos/keep.png';
    $orphaned = 'project-logos/orphan.svgz';
    $brandingSvg = 'branding/logo.SVG';
    $brandingRaster = 'branding/keep.ico';
    $unrelatedSvg = 'unrelated/keep.svg';

    $public->put($projectSvg, 'legacy');
    $public->put($orphaned, 'legacy');
    $local->put($brandingSvg, 'legacy copy');
    $configured->put($projectSvg, 'legacy copy');
    $configured->put($brandingSvg, 'legacy');
    $configured->put($projectRaster, 'raster');
    $configured->put($brandingRaster, 'raster');
    $configured->put($unrelatedSvg, 'unrelated');

    $project = Project::factory()->create(['logo_path' => $projectSvg]);
    $rasterProject = Project::factory()->create(['logo_path' => $projectRaster]);
    $settings = app(SettingsRepositoryService::class);
    $settings->setMany(['project_logo' => $brandingSvg, 'public_favicon' => $brandingRaster]);

    $options = ['--force' => true, '--no-migrate' => true, '--no-permissions' => true];
    $this->artisan(UpgradeCommand::class, $options)->assertSuccessful();
    $this->artisan(UpgradeCommand::class, $options)->assertSuccessful();

    $public->assertMissing([$projectSvg, $orphaned]);
    $local->assertMissing($brandingSvg);
    $configured->assertMissing([$projectSvg, $brandingSvg]);
    $configured->assertExists([$projectRaster, $brandingRaster, $unrelatedSvg]);

    expect($project->refresh()->logo_path)->toBeNull()
        ->and($rasterProject->refresh()->logo_path)->toBe($projectRaster)
        ->and($settings->all()['project_logo'])->toBeNull()
        ->and($settings->all()['public_favicon'])->toBe($brandingRaster);
});
