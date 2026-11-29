<?php

declare(strict_types=1);

use App\Services\Upgrade\ConfigurationCache;
use App\Services\Upgrade\UpgradeCacheWorkflow;

/**
 * Behavioural coverage for the clear-first upgrade helpers (app-ui #301 / F35),
 * mirrored from standards/php/upgrade/tests/behaviour.php.
 */
it('purges the configuration cache file and reports absence', function (): void {
    $root = sys_get_temp_dir().'/excubia-upgrade-cache-'.bin2hex(random_bytes(4));
    mkdir($root.'/bootstrap/cache', 0777, true);
    $cachePath = $root.'/bootstrap/cache/config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");

    expect(ConfigurationCache::purge($cachePath))->toBeTrue()
        ->and(ConfigurationCache::isAbsent($cachePath))->toBeTrue();

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $fileInfo) {
        $fileInfo->isDir() ? rmdir($fileInfo->getPathname()) : unlink($fileInfo->getPathname());
    }

    rmdir($root);
});

it('prefers CLI --env then process APP_ENV and never synthesises a target', function (): void {
    expect(UpgradeCacheWorkflow::targetEnvironment('staging', 'production'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, 'staging'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, null))->toBeNull();
});

it('detects disagreement between process/CLI target and cached environment', function (): void {
    expect(UpgradeCacheWorkflow::environmentDisagrees('staging', 'production'))->toBeTrue()
        ->and(UpgradeCacheWorkflow::environmentDisagrees(null, 'production'))->toBeFalse();
});

it('forwards --env only when a target is set', function (): void {
    expect(UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'excubia:upgrade',
        ['force'],
        fn (string $option) => $option === 'force',
        'staging',
    ))->toBe(['/usr/bin/php', 'artisan', 'excubia:upgrade', '--no-interaction', '--env=staging', '--force']);

    expect(UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'excubia:upgrade',
        [],
        fn (string $option) => false,
        null,
    ))->toBe(['/usr/bin/php', 'artisan', 'excubia:upgrade', '--no-interaction']);
});

it('scrubs APP_ENV for children when no target was set', function (): void {
    $environment = UpgradeCacheWorkflow::workerEnvironment(null);

    expect($environment['APP_ENV'])->toBeFalse()
        ->and(UpgradeCacheWorkflow::isCacheWorker($environment))->toBeTrue()
        ->and(UpgradeCacheWorkflow::clearChildEnvironment(null)['APP_ENV'])->toBeFalse();
});

it('builds a config:clear command and has no recache helper', function (): void {
    expect(UpgradeCacheWorkflow::configClearCommand('/usr/bin/php', null))
        ->toBe(['/usr/bin/php', 'artisan', 'config:clear', '--no-interaction'])
        ->and(method_exists(UpgradeCacheWorkflow::class, 'recacheCommands'))->toBeFalse();
});

it('preserves non-zero child exit statuses', function (): void {
    expect(UpgradeCacheWorkflow::preserveExitCode(0))->toBe(0)
        ->and(UpgradeCacheWorkflow::preserveExitCode(42))->toBe(42);
});

it('accepts clear-then-steps-then-queue:restart wiring without a cache rebuild', function (): void {
    $handleBody = <<<'PHP'
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }
        $this->call('migrate');
        $this->call('optimize:clear');
        $this->call('queue:restart');
        return self::SUCCESS;
    PHP;

    expect(UpgradeCacheWorkflow::validateHandleWiring($handleBody))->toBe([]);
});

it('rejects migrate before the guard and any config:cache rebuild', function (): void {
    $broken = <<<'PHP'
        $this->call('migrate');
        $this->beginUpgradeWithFreshConfiguration();
        $this->call('config:cache');
        $this->call('queue:restart');
    PHP;

    $errors = UpgradeCacheWorkflow::validateHandleWiring($broken);

    expect(array_filter($errors, fn (string $error) => str_contains($error, 'migrate before begin')))->not->toBeEmpty()
        ->and(array_filter($errors, fn (string $error) => str_contains($error, 'config:cache')))->not->toBeEmpty();
});
