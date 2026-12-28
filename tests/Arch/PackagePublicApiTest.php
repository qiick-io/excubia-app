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

it('allows only public Qiick package classes and explicitly deferred uses', function (): void {
    // Remove these entries when the corresponding package API is adopted.
    $deferredUses = [
        'Http/Controllers/Settings/TwoFactorSignInController.php' => ['Qiick\Oidc\Services\IdentitySessionService'],
        'Http/Middleware/SetResponseLanguageMiddleware.php' => ['Qiick\HttpBasics\Http\VaryHeaderMerger'],
        'Services/StepUp/StepUpOidcService.php' => ['Qiick\Oidc\Services\IdentitySessionService'],
    ];
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $violations = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 2).'/app') as $file) {
        $relativePath = $file->getRelativePathname();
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

            if (preg_match('~(?:/\*\*|\*)\h*@internal\b~', $class->getDocComment() ?: '') === 1
                && ! in_array($class->getName(), $deferredUses[$relativePath] ?? [], true)) {
                $violations[] = $relativePath.' uses '.$reference;
            }
        }
    }

    expect($violations)->toBe([]);
});
