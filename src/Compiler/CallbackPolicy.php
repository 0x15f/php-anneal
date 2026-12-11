<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionMethod;
use ReflectionNamedType;

/** Prove that the installed callback implementation does nothing for empty attributes. */
final class CallbackPolicy
{
    public static function forContainer(array $guards): array
    {
        $method = new ReflectionMethod('Illuminate\\Container\\Container', 'fireAfterResolvingAttributeCallbacks');
        $parameters = $method->getParameters();
        $return = $method->getReturnType();
        if (! $method->isPublic() || $method->isStatic() || $method->isGenerator() || $method->returnsReference() || $method->getAttributes() !== [] || count($parameters) !== 2
            || ! ($type = $parameters[0]->getType()) instanceof ReflectionNamedType || $type->getName() !== 'array'
            || $parameters[1]->getType() !== null || $method->getFileName() === false
            || ($return !== null && (! $return instanceof ReflectionNamedType || $return->getName() !== 'void'))) {
            return [];
        }
        foreach ($parameters as $parameter) {
            if ($parameter->isPassedByReference() || $parameter->isVariadic() || $parameter->getAttributes() !== []) {
                return [];
            }
        }
        foreach ($guards as $guard) {
            if (! $method->getDeclaringClass()->hasMethod($guard) || $method->getDeclaringClass()->getMethod($guard)->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return [];
            }
        }
        foreach ((new NodeFinder)->findInstanceOf(Syntax::file($method->getFileName()), Node\Stmt\ClassMethod::class) as $node) {
            if ($node->name->toString() !== $method->getName() || $node->getStartLine() !== $method->getStartLine() || $node->getEndLine() !== $method->getEndLine()) {
                continue;
            }
            $statements = array_values(array_filter($node->stmts ?? [], static fn ($statement) => ! $statement instanceof Node\Stmt\Nop));
            if (count($statements) === 1 && $statements[0] instanceof Node\Stmt\Foreach_
                && $statements[0]->expr instanceof Node\Expr\Variable && $statements[0]->expr->name === $parameters[0]->getName()) {
                Metadata::useClass($method->getDeclaringClass());

                return ['owner' => $method->getDeclaringClass()->getName(), 'file' => $method->getFileName(), 'guards' => $guards];
            }
        }

        return [];
    }
}
