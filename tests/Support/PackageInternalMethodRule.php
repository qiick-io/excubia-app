<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Type;

/** @implements Rule<Expr> */
final class PackageInternalMethodRule implements Rule
{
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof New_) {
            return $this->checkMethods($scope->getType($node), ['__construct']);
        }

        if ($node instanceof StaticCall) {
            $type = $node->class instanceof Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class)->getObjectTypeOrClassStringObjectType();
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
            $type = $scope->getType($node->var);
        } else {
            return [];
        }

        $names = $node->name instanceof Identifier
            ? [$node->name->toString()]
            : array_map(static fn (ConstantStringType $name): string => $name->getValue(), $scope->getType($node->name)->getConstantStrings());

        return $this->checkMethods($type, $names);
    }

    /** @param list<string> $names */
    private function checkMethods(Type $type, array $names): array
    {
        $errors = [];

        foreach ($type->getObjectClassReflections() as $class) {
            foreach ($names as $name) {
                if (! $class->hasNativeMethod($name)) {
                    continue;
                }

                $method = $class->getNativeMethod($name);
                $owner = $method->getDeclaringClass()->getName();
                if (str_starts_with($owner, 'Qiick\\') && $method->isInternal()->yes()) {
                    $errors[] = RuleErrorBuilder::message('Use of internal Qiick method '.$owner.'::'.$method->getName().'().')
                        ->identifier('qiick.internalMethod')->nonIgnorable()->build();
                }
            }
        }

        return $errors;
    }
}
