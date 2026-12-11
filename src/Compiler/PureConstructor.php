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
        return self::reason($class) === null;
    }

    public static function reason(ReflectionClass $class): ?string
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
                return 'Property $'.$property->getName().' is static, attributed or has hooks.';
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
                        return 'Property $'.$property->name->toString().' has a non-null default expression.';
                    }
                }
            }
        }
        if (! $found) {
            return 'The class declaration could not be identified.';
        }
        if (($constructor = $class->getConstructor()) === null) {
            return null;
        }
        if ($constructor->getAttributes() !== []) {
            return 'The constructor has attributes.';
        }
        foreach (NativeMethod::read($class->getName(), '__construct')->stmts ?? [] as $statement) {
            if ($statement instanceof Node\Stmt\Nop) {
                continue;
            }
            if (! $statement instanceof Node\Stmt\Expression || ! $statement->expr instanceof Node\Expr\Assign) {
                return 'The constructor contains statements beyond direct property assignment.';
            }
            $assignment = $statement->expr;
            if (! $assignment->var instanceof Node\Expr\PropertyFetch || ! $assignment->var->var instanceof Node\Expr\Variable || $assignment->var->var->name !== 'this'
                || ! $assignment->var->name instanceof Node\Identifier || ! $assignment->expr instanceof Node\Expr\Variable || ! is_string($assignment->expr->name)) {
                return 'The constructor contains a computed assignment.';
            }
            $name = $assignment->var->name->toString();
            $parameter = $parameters[$assignment->expr->name] ?? null;
            if ($parameter === null || isset($stored[$parameter->getName()]) || isset($targets[$name]) || ! $class->hasProperty($name)) {
                return 'A parameter or property is not stored exactly once in a declared property.';
            }
            $property = $class->getProperty($name);
            $type = $property->getType();
            $parameterType = $parameter->getType();
            if ($type !== null && (! $type instanceof ReflectionNamedType || ! $parameterType instanceof ReflectionNamedType
                || $type->isBuiltin() || $type->getName() !== $parameterType->getName())) {
                return 'Property $'.$name.' has an unsupported or different parameter type.';
            }
            $stored[$parameter->getName()] = true;
            $targets[$name] = true;
        }

        return count($stored) === count($parameters) ? null : 'Not every constructor parameter is stored in a property.';
    }
}
