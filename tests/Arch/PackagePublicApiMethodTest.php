<?php

declare(strict_types=1);

namespace Tests\Arch;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\PackageInternalMethodRule;

/**
 * Let PHPStan resolve actual receiver types, including injections and inherited methods.
 *
 * @extends RuleTestCase<PackageInternalMethodRule>
 */
final class PackagePublicApiMethodTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__.'/package-api-phpstan.neon'];
    }

    protected function getRule(): Rule
    {
        return new PackageInternalMethodRule;
    }

    public function test_product_uses_only_public_package_methods(): void
    {
        $root = dirname(__DIR__, 2);
        $directories = array_map(static fn (string $directory): string => "$root/$directory", ['app', 'bootstrap', 'config', 'database', 'routes', 'tests']);
        $files = Finder::create()->files()->name('*.php')->exclude('cache')->in($directories);

        // Full PHPStan checks inline ignores for rules outside this test.
        $errors = array_filter(
            $this->gatherAnalyserErrors($this->candidateFiles($files)),
            static fn (Error $error): bool => $error->getIdentifier() !== 'ignore.unmatchedIdentifier',
        );

        $this->assertSame([], array_map(
            static fn (Error $error): string => $error->getFile().':'.$error->getLine().' '.$error->getMessage(),
            $errors,
        ));
    }

    public function test_reports_internal_methods_on_public_classes(): void
    {
        $files = Finder::create()->files()->name('package-methods.php.stub')->in(__DIR__.'/fixtures');

        $this->analyse($this->candidateFiles($files), [
            ['Use of internal Qiick method Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::recordCallbackLogin().', 13],
            ['Use of internal Qiick method Qiick\\Access\\EffectivePermissionResolver::flushIfResolved().', 15],
            ['Use of internal Qiick method Qiick\\Oidc\\Services\\StepUpAuthenticationService::__construct().', 16],
            ['Use of internal Qiick method Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::pullCallbackLogin().', 18],
            ['Use of internal Qiick method Qiick\\Access\\EffectivePermissionResolver::isAccountActive().', 21],
            ['Use of internal Qiick method Qiick\\Access\\EffectivePermissionResolver::hasEffectiveSuperAdminAssignment().', 22],
            ['Use of internal Qiick method Qiick\\Access\\EffectivePermissionResolver::cachedVerdictCount().', 23],
        ]);
    }

    /** @return list<string> */
    private function candidateFiles(Finder $files): array
    {
        $internalMethods = $this->internalMethodNames(dirname(__DIR__, 2).'/vendor/qiick');
        $parser = (new ParserFactory)->createForHostVersion();
        $traverser = new NodeTraverser(new NameResolver);
        $finder = new NodeFinder;
        $candidates = [];

        // Resolve types only where a call could name an internal method, keeping the scan within Pest's memory budget.
        foreach ($files as $file) {
            $nodes = $traverser->traverse($parser->parse($file->getContents()) ?? []);
            if ($finder->findFirst($nodes, fn (Node $node): bool => $this->couldCallInternalMethod($node, $internalMethods)) !== null) {
                $candidates[] = $file->getPathname();
            }
        }

        return $candidates;
    }

    /** @return array<string, true> */
    private function internalMethodNames(string $directory): array
    {
        $names = [];
        $parser = (new ParserFactory)->createForHostVersion();
        $finder = new NodeFinder;

        foreach (Finder::create()->files()->name('*.php')->contains('@internal')->in($directory) as $file) {
            foreach ($finder->findInstanceOf($parser->parse($file->getContents()) ?? [], Stmt\ClassMethod::class) as $method) {
                if (preg_match('~(?:/\*\*|\*)\h*@internal\b~', $method->getDocComment()?->getText() ?? '') === 1) {
                    $names[$method->name->toLowerString()] = true;
                }
            }
        }

        return $names;
    }

    /** @param array<string, true> $internalMethods */
    private function couldCallInternalMethod(Node $node, array $internalMethods): bool
    {
        if ($node instanceof Expr\New_) {
            $class = $node->class instanceof Stmt\Class_ ? $node->class->extends : $node->class;
            if (! $class instanceof Name) {
                return $class instanceof Expr;
            }

            if ($class->isSpecialClassName() || ! class_exists($class->toString())) {
                return true;
            }

            $constructor = (new ReflectionClass($class->toString()))->getConstructor();

            return $constructor !== null
                && str_starts_with($constructor->getDeclaringClass()->getName(), 'Qiick\\')
                && preg_match('~(?:/\*\*|\*)\h*@internal\b~', $constructor->getDocComment() ?: '') === 1;
        }

        return ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall)
            && (! $node->name instanceof Identifier || isset($internalMethods[$node->name->toLowerString()]));
    }
}
