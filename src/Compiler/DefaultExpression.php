<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/** Read default syntax without executing object initializers or freezing configuration values. */
final class DefaultExpression
{
    public static function for(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        $file = $function->getFileName();
        $line = $function->getStartLine();
        if ($file === false || $line === false || ! is_file($file)) {
            throw new LogicException('Default source is not a stable file.');
        }
        $class = $parameter->getDeclaringClass();
        $methods = $class === null ? [] : self::sourceMethods($class, $function->getName(), $line, Syntax::file($file));
        $matches = [];
        foreach ($methods as $method) {
            foreach ($method->params as $position => $candidate) {
                if ($position === $parameter->getPosition() && $candidate->var instanceof Node\Expr\Variable
                    && $candidate->var->name === $parameter->getName() && $candidate->default !== null) {
                    $matches[] = $candidate->default;
                }
            }
        }
        if (count($matches) === 1) {
            return '('.(new Standard)->prettyPrintExpr(self::resolve($matches[0], $parameter)).')';
        }
        throw new LogicException('Default expression could not be proven from source.');
    }

    /** Identify the actual source body, including consumed trait aliases. */
    public static function method(ReflectionMethod $method): Node\Stmt\ClassMethod
    {
        $file = $method->getFileName();
        $line = $method->getStartLine();
        if ($file === false || $line === false || ! is_file($file)) {
            throw new LogicException('Constructor source is not a stable file.');
        }
        $matches = self::sourceMethods($method->getDeclaringClass(), $method->getName(), $line, Syntax::file($file));
        if (count($matches) !== 1) {
            throw new LogicException('Constructor source is ambiguous.');
        }

        return array_values($matches)[0];
    }

    /** Follow actual class/trait ownership and aliases; equal source lines alone do not prove identity. */
    private static function sourceMethods(ReflectionClass $class, string $name, int $line, array $nodes, array $seen = []): array
    {
        $key = strtolower($class->getName().'::'.$name);
        if (isset($seen[$key])) {
            return [];
        }
        $seen[$key] = true;
        $owned = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $declaration) {
            if (! isset($declaration->namespacedName) || $declaration->namespacedName->toString() !== $class->getName()) {
                continue;
            }
            foreach ($declaration->getMethods() as $method) {
                if (strcasecmp($method->name->toString(), $name) === 0 && $method->getStartLine() <= $line && $method->name->getStartLine() >= $line) {
                    $owned[spl_object_id($method)] = $method;
                }
            }
        }
        if ($owned !== []) {
            return $owned;
        }
        foreach ($class->getTraitAliases() as $alias => $origin) {
            if (strcasecmp($alias, $name) === 0) {
                [$trait, $original] = explode('::', $origin, 2);

                return self::sourceMethods(new ReflectionClass($trait), $original, $line, $nodes, $seen);
            }
        }
        $methods = [];
        foreach ($class->getTraits() as $trait) {
            $methods += self::sourceMethods($trait, $name, $line, $nodes, $seen);
        }

        return $methods;
    }

    private static function resolve(Node\Expr $node, ReflectionParameter $parameter): Node\Expr
    {
        if ($node instanceof Node\Scalar\String_ || $node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_) {
            return $node;
        }
        if ($node instanceof Node\Expr\ConstFetch) {
            if ($node->name instanceof Node\Name\FullyQualified || in_array(strtolower($node->name->toString()), ['null', 'true', 'false'], true)) {
                return $node;
            }
            throw new LogicException('Lexically resolved constant defaults retain runtime reflection.');
        }
        if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $class = $node->class->toString();
            if ($class === 'self') {
                $class = $parameter->getDeclaringClass()->getName();
            } elseif ($class === 'parent') {
                if (($parent = $parameter->getDeclaringClass()->getParentClass()) === false) {
                    throw new LogicException('A parent constant without a declaring parent retains native default evaluation.');
                }
                $class = $parent->getName();
            } elseif (! $node->class instanceof Node\Name\FullyQualified) {
                throw new LogicException('Relative class default requires the original declaration scope.');
            }
            $constant = $node->name->toString();
            if (strtolower($constant) !== 'class') {
                if (! class_exists($class, false) && ! interface_exists($class, false) && ! trait_exists($class, false)) {
                    throw new LogicException('An unloaded constant owner retains native default evaluation.');
                }
                $reflection = (new ReflectionClass($class))->getReflectionConstant($constant);
                if ($reflection === false || ! $reflection->isPublic()) {
                    throw new LogicException('Non-public constant defaults retain their original scope.');
                }
            }

            return new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($class), $node->name);
        }
        if ($node instanceof Node\Expr\Array_) {
            $items = [];
            foreach ($node->items as $item) {
                if ($item->byRef) {
                    throw new LogicException('Complex array defaults retain runtime construction.');
                }
                $items[] = new Node\ArrayItem(self::resolve($item->value, $parameter), $item->key === null ? null : self::resolve($item->key, $parameter), unpack: $item->unpack);
            }

            return new Node\Expr\Array_($items, ['kind' => Node\Expr\Array_::KIND_SHORT]);
        }
        if ($node instanceof Node\Expr\ArrayDimFetch && $node->dim !== null) {
            return new Node\Expr\ArrayDimFetch(self::resolve($node->var, $parameter), self::resolve($node->dim, $parameter));
        }
        if ($node instanceof Node\Expr\UnaryMinus || $node instanceof Node\Expr\UnaryPlus
            || $node instanceof Node\Expr\BooleanNot || $node instanceof Node\Expr\BitwiseNot) {
            $copy = clone $node;
            $copy->expr = self::resolve($node->expr, $parameter);

            return $copy;
        }
        if ($node instanceof Node\Expr\Ternary) {
            $copy = clone $node;
            $copy->cond = self::resolve($node->cond, $parameter);
            $copy->if = $node->if === null ? null : self::resolve($node->if, $parameter);
            $copy->else = self::resolve($node->else, $parameter);

            return $copy;
        }
        if ($node instanceof Node\Expr\BinaryOp) {
            $copy = clone $node;
            $copy->left = self::resolve($node->left, $parameter);
            $copy->right = self::resolve($node->right, $parameter);

            return $copy;
        }
        throw new LogicException('Object, magic-location and other dynamic default initializers retain runtime construction.');
    }
}
