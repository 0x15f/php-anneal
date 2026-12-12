<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Metadata;
use Anneal\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;

/** Discover constructor candidates without creating an application or middleware. */
final class HttpRoots
{
    public static function classes(): array
    {
        $name = 'Illuminate\\Foundation\\Configuration\\Middleware';
        if (! class_exists($name)) {
            return [];
        }
        $class = new ReflectionClass($name);
        if (! $class->hasMethod('getGlobalMiddleware') || ($file = $class->getFileName()) === false) {
            return [];
        }
        $getter = $class->getMethod('getGlobalMiddleware');
        if ($getter->getDeclaringClass()->getName() !== $name || ! $getter->isPublic() || $getter->isStatic()) {
            return [];
        }
        $declaration = (new NodeFinder)->findFirst(Syntax::file($file), static fn (Node $node): bool => $node instanceof Node\Stmt\Class_
            && isset($node->namespacedName) && $node->namespacedName->toString() === $name);
        if (! $declaration instanceof Node\Stmt\Class_ || ($method = $declaration->getMethod('getGlobalMiddleware')) === null) {
            return [];
        }
        $names = self::fromGetter($method);
        if ($names !== []) {
            Metadata::useClass($class);
        }

        return $names;
    }

    /** Only the stock literal default-list expression contributes optional roots. */
    public static function fromGetter(Node\Stmt\ClassMethod $method): array
    {
        if (! $method->isPublic() || $method->isStatic() || $method->byRef || $method->params !== []) {
            return [];
        }
        $first = $method->stmts[0] ?? null;
        if (! $first instanceof Node\Stmt\Expression || ! $first->expr instanceof Node\Expr\Assign
            || ! $first->expr->var instanceof Node\Expr\Variable || $first->expr->var->name !== 'middleware') {
            return [];
        }
        $value = $first->expr->expr;
        if (! $value instanceof Node\Expr\Ternary || $value->if !== null || ! self::property($value->cond, 'global')) {
            return [];
        }
        $filter = self::argument($value->else, 'array_values');
        $list = $filter === null ? null : self::argument($filter, 'array_filter');
        if (! $list instanceof Node\Expr\Array_) {
            return [];
        }
        $names = [];
        foreach ($list->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef) {
                return [];
            }
            $entry = $item->value;
            if ($entry instanceof Node\Expr\Ternary) {
                if (! self::property($entry->cond, 'trustHosts') || ! $entry->else instanceof Node\Expr\ConstFetch
                    || strtolower($entry->else->name->toString()) !== 'null' || $entry->if === null) {
                    return [];
                }
                $entry = $entry->if;
            }
            if (! $entry instanceof Node\Expr\ClassConstFetch || ! $entry->class instanceof Node\Name
                || ! $entry->name instanceof Node\Identifier || strtolower($entry->name->toString()) !== 'class') {
                return [];
            }
            $name = $entry->class->toString();
            if (! str_starts_with($name, 'Illuminate\\') || ! str_contains($name, '\\Middleware\\') || ! class_exists($name)) {
                return [];
            }
            $class = new ReflectionClass($name);
            if (! $class->isInstantiable() || ! $class->hasMethod('handle') || ! $class->getMethod('handle')->isPublic()) {
                return [];
            }
            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    private static function property(Node\Expr $node, string $name): bool
    {
        return $node instanceof Node\Expr\PropertyFetch && $node->var instanceof Node\Expr\Variable
            && $node->var->name === 'this' && $node->name instanceof Node\Identifier && $node->name->toString() === $name;
    }

    private static function argument(Node\Expr $node, string $name): ?Node\Expr
    {
        if (! $node instanceof Node\Expr\FuncCall || ! $node->name instanceof Node\Name || $node->name->toString() !== $name
            || count($node->args) !== 1 || ! $node->args[0] instanceof Node\Arg || $node->args[0]->unpack || $node->args[0]->name !== null) {
            return null;
        }

        return $node->args[0]->value;
    }
}
