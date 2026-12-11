<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\StableClass;
use Anneal\Source\Syntax;
use PhpParser\Node;
use ReflectionClass;
use ReflectionNamedType;

/** Prove storage-only initialization without evaluating property defaults. */
final class PureConstructor
{
    public static function supports(ReflectionClass $class): bool
    {
        $parameters = [];
        $stored = [];
        $targets = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
            if ($parameter->isPromoted()) {
                $stored[$parameter->getName()] = true;
                $targets[$parameter->getName()] = true;
            }
        }
        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || $property->getAttributes() !== [] || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return false;
            }
        }
        $found = false;
        foreach (StableClass::declarations(Syntax::file($class->getFileName())) as $declaration) {
            if (! isset($declaration->namespacedName) || $declaration->namespacedName->toString() !== $class->getName()) {
                continue;
            }
            $found = true;
            foreach ($declaration->stmts as $statement) {
                if (! $statement instanceof Node\Stmt\Property) {
                    continue;
                }
                foreach ($statement->props as $property) {
                    if ($property->default !== null && (! $property->default instanceof Node\Expr\ConstFetch || strtolower($property->default->name->toString()) !== 'null')) {
                        return false;
                    }
                }
            }
        }
        if (! $found) {
            return false;
        }
        if (($constructor = $class->getConstructor()) === null) {
            return true;
        }
        if ($constructor->getAttributes() !== []) {
            return false;
        }
        foreach (NativeMethod::read($class->getName(), '__construct')->stmts ?? [] as $statement) {
            if ($statement instanceof Node\Stmt\Nop) {
                continue;
            }
            if (! $statement instanceof Node\Stmt\Expression || ! $statement->expr instanceof Node\Expr\Assign) {
                return false;
            }
            $assignment = $statement->expr;
            if (! $assignment->var instanceof Node\Expr\PropertyFetch || ! $assignment->var->var instanceof Node\Expr\Variable || $assignment->var->var->name !== 'this'
                || ! $assignment->var->name instanceof Node\Identifier || ! $assignment->expr instanceof Node\Expr\Variable || ! is_string($assignment->expr->name)) {
                return false;
            }
            $name = $assignment->var->name->toString();
            $parameter = $parameters[$assignment->expr->name] ?? null;
            if ($parameter === null || isset($stored[$parameter->getName()]) || isset($targets[$name]) || ! $class->hasProperty($name)) {
                return false;
            }
            $property = $class->getProperty($name);
            $type = $property->getType();
            $parameterType = $parameter->getType();
            if ($type !== null && (! $type instanceof ReflectionNamedType || ! $parameterType instanceof ReflectionNamedType
                || $type->isBuiltin() || $type->getName() !== $parameterType->getName())) {
                return false;
            }
            $stored[$parameter->getName()] = true;
            $targets[$name] = true;
        }

        return count($stored) === count($parameters);
    }
}
