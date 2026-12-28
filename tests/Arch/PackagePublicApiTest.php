<?php

declare(strict_types=1);

use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

it('uses only public classes from the adopted package APIs', function (): void {
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $violations = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 2).'/app') as $file) {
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
            if (preg_match('/^Qiick\\\\(?:Access|McpOAuth|Settings)\\\\/i', $reference) !== 1
                || ! (class_exists($reference) || interface_exists($reference) || trait_exists($reference))) {
                continue;
            }

            if (preg_match('~(?:/\*\*|\*)\h*@internal\b~', (new ReflectionClass($reference))->getDocComment() ?: '') === 1) {
                $violations[] = $file->getRelativePathname().' uses '.$reference;
            }
        }
    }

    expect($violations)->toBe([]);
});
