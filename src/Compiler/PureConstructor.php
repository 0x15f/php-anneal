<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\StableClass;
use Elide\Source\Syntax;
use PhpParser\Node;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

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
                $owner = $parameter->getDeclaringClass() ?? $class;
                $original = $owner->getProperty($parameter->getName());
                $property = $original->isPrivate() || ! $class->hasProperty($parameter->getName()) ? $original : $class->getProperty($parameter->getName());
                if (self::restrictedWrite($property, $owner->getName())) {
                    return 'A promoted property write requires its declaring scope.';
                }
                $stored[$parameter->getName()] = true;
                $targets[$parameter->getName()] = true;
            }
        }
        foreach ($class->getProperties() as $property) {
            if ($property->getAttributes() !== [] || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return 'Property $'.$property->getName().' is attributed or has hooks.';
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
                    if ($property->default !== null && ! self::literal($property->default)) {
                        return 'Property $'.$property->name->toString().' has a default expression outside the supported literal subset.';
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
        foreach (DefaultExpression::method($constructor)->stmts ?? [] as $statement) {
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
            if (self::restrictedWrite($property, $constructor->getDeclaringClass()->getName())) {
                return 'Property $'.$name.' requires its declaring scope for initialization.';
            }
            if ($property->isStatic()) {
                return 'The constructor assigns an instance parameter to static property $'.$name.'.';
            }
            $type = $property->getType();
            $parameterType = $parameter->getType();
            if ($type !== null && (! $type instanceof ReflectionNamedType || ! $parameterType instanceof ReflectionNamedType
                || $type->getName() !== $parameterType->getName() || ($parameterType->allowsNull() && ! $type->allowsNull()))) {
                return 'Property $'.$name.' has an unsupported or different parameter type.';
            }
            $stored[$parameter->getName()] = true;
            $targets[$name] = true;
        }

        return count($stored) === count($parameters) ? null : 'Not every constructor parameter is stored in a property.';
    }

    private static function restrictedWrite(\ReflectionProperty $property, string $scope): bool
    {
        return $property->getDeclaringClass()->getName() !== $scope
            && ($property->isReadOnly() || (method_exists($property, 'isPrivateSet') && $property->isPrivateSet()));
    }

    /** Omit literal primitive defaults; the engine initializes them at each call. */
    public static function omittedDefault(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();
        if (! $parameter->isDefaultValueAvailable() || ! $parameter->isOptional() || $parameter->isVariadic() || $parameter->isPassedByReference()
            || $parameter->getAttributes() !== [] || ($type !== null && (! $type instanceof ReflectionNamedType || ! $type->isBuiltin()))) {
            return false;
        }
        $class = $parameter->getDeclaringClass();
        if ($class === null) {
            return false;
        }
        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return false;
        }
        $syntax = DefaultExpression::method($constructor)->params[$parameter->getPosition()]->default ?? null;

        return $syntax instanceof Node\Expr && self::literal($syntax);
    }

    /** Recognize syntax only: never ask reflection to evaluate an initializer. */
    private static function literal(Node\Expr $value, int $depth = 0): bool
    {
        if ($depth > 64) {
            return false;
        }
        if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_ || $value instanceof Node\Scalar\Float_) {
            return true;
        }
        if ($value instanceof Node\Expr\BinaryOp\Mul) {
            return self::integerProduct($value, $depth) !== null;
        }
        if ($value instanceof Node\Expr\ConstFetch) {
            return in_array(strtolower($value->name->toString()), ['null', 'true', 'false'], true);
        }
        if ($value instanceof Node\Expr\UnaryMinus || $value instanceof Node\Expr\UnaryPlus) {
            return $value->expr instanceof Node\Scalar\Int_ || $value->expr instanceof Node\Scalar\Float_;
        }
        if (! $value instanceof Node\Expr\Array_) {
            return false;
        }
        foreach ($value->items as $item) {
            if ($item->byRef || $item->unpack || ! self::literal($item->value, $depth + 1)) {
                return false;
            }
            if ($item->key !== null && ! self::key($item->key, count($value->items))) {
                return false;
            }
        }

        return true;
    }

    /** Bounded integer syntax only; no constants, reflection defaults or PHP eval. */
    private static function integerProduct(Node\Expr $value, int $depth): ?int
    {
        if ($depth > 64) {
            return null;
        }
        if ($value instanceof Node\Scalar\Int_) {
            return $value->value >= 0 ? $value->value : null;
        }
        if (! $value instanceof Node\Expr\BinaryOp\Mul) {
            return null;
        }
        $left = self::integerProduct($value->left, $depth + 1);
        $right = self::integerProduct($value->right, $depth + 1);
        if ($left === null || $right === null || ($right !== 0 && $left > intdiv(PHP_INT_MAX, $right))) {
            return null;
        }

        return $left * $right;
    }

    private static function key(Node\Expr $key, int $headroom): bool
    {
        if ($key instanceof Node\Scalar\String_) {
            // PHP only coerces canonical, in-range integer strings to keys.
            // A round trip distinguishes them from numeric-looking strings.
            $number = (int) $key->value;

            return (string) $number !== $key->value || $number <= PHP_INT_MAX - $headroom;
        }
        $number = null;
        if ($key instanceof Node\Scalar\Int_) {
            $number = $key->value;
        } elseif (($key instanceof Node\Expr\UnaryMinus || $key instanceof Node\Expr\UnaryPlus) && $key->expr instanceof Node\Scalar\Int_) {
            $number = $key instanceof Node\Expr\UnaryMinus ? -$key->expr->value : $key->expr->value;
        }

        // Leave space for all implicit appends; proving purity must exclude
        // integer-index overflow and float-key deprecation callbacks.
        return is_int($number) && $number <= PHP_INT_MAX - $headroom;
    }
}
