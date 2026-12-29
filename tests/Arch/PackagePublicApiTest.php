<?php

declare(strict_types=1);

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Qiick\Excubia\Laravel\ExcubiaHeartbeatCommand;
use Symfony\Component\Finder\Finder;

it('allows only public Qiick package classes and explicitly deferred uses', function (): void {
    $deferredUses = [
        'app/Services/SelfMonitoringService.php' => [
            'Qiick\\Excubia\\Configuration\\ExcubiaConfigurationLoader' => 'Needs LocalTelemetryService::validateOptions(Application $application, LocalTelemetryOptionsData $options): void to reject invalid configuration before draining buffers.',
        ],
        'tests/Feature/Projects/SystemTelemetryTest.php' => [
            'Qiick\\Excubia\\Contracts\\DiskSpaceContract' => 'Needs a public DiskSpaceContract exposing usedPercent(string $directory): ?int and usage(string $directory): ?array for deterministic disk samples.',
            'Qiick\\Excubia\\Contracts\\ServerResourcesContract' => 'Needs a public ServerResourcesContract exposing loadAverages(): ?array, cpuCoreCount(): ?int, memory(): ?array, cpuLimit(): ?float and isContainer(): bool for deterministic host samples.',
        ],
    ];
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $violations = [];
    $usedDeferrals = [];
    $root = dirname(__DIR__, 2);
    $directories = array_map(static fn (string $directory): string => "$root/$directory", ['app', 'bootstrap', 'config', 'database', 'routes', 'tests']);

    foreach (Finder::create()->files()->name('*.php')->exclude('cache')->in($directories) as $file) {
        $relativePath = substr($file->getPathname(), strlen($root) + 1);
        $nodes = $traverser->traverse($parser->parse($file->getContents()) ?? []);
        $references = array_map(static fn (Name\FullyQualified $name): string => $name->toString(), $finder->findInstanceOf($nodes, Name\FullyQualified::class));

        // NameResolver resolves references, but leaves imports intact, including unused imports.
        foreach ($finder->findInstanceOf($nodes, Use_::class) as $import) {
            foreach ($import->uses as $alias) {
                $references[] = $alias->name->toString();
            }
        }

        foreach ($finder->findInstanceOf($nodes, GroupUse::class) as $import) {
            foreach ($import->uses as $alias) {
                $references[] = $import->prefix.'\\'.$alias->name;
            }
        }

        foreach (array_unique($references) as $reference) {
            if (! str_starts_with(strtolower($reference), 'qiick\\')
                || ! (class_exists($reference) || interface_exists($reference) || trait_exists($reference))) {
                continue;
            }

            $class = new ReflectionClass($reference);

            $className = $class->getName();
            $docComment = $class->getDocComment() ?: '';
            // Core also has unannotated implementation classes. Its heartbeat key is a documented contract.
            $isUnpublishedCoreClass = str_starts_with($className, 'Qiick\\Excubia\\')
                && $className !== ExcubiaHeartbeatCommand::class
                && ! str_contains($docComment, '@api');

            if (! $isUnpublishedCoreClass && preg_match('~(?:/\*\*|\*)\h*@internal\b~', $docComment) !== 1) {
                continue;
            }

            if (isset($deferredUses[$relativePath][$className])) {
                $usedDeferrals[$relativePath][$className] = true;
            } else {
                $violations[] = $relativePath.' uses '.$reference;
            }
        }
    }

    expect($violations)->toBe([]);

    foreach ($deferredUses as $path => $classes) {
        expect(array_diff_key($classes, $usedDeferrals[$path] ?? []))->toBe([]);
    }
});
