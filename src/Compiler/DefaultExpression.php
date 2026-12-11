<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Source\Syntax;
use LogicException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use ReflectionClass;
use ReflectionParameter;

/** Read default syntax without executing object initializers or freezing configuration values. */
final class DefaultExpression
{
    public static function for(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        $file = $function->getFileName();
        if ($file === false || ! is_file($file)) {
            throw new LogicException('Default source is not a stable file.');
        }
        $finder = new NodeFinder;
        $matches = [];
        foreach ($finder->findInstanceOf(Syntax::file($file), Node\Stmt\ClassMethod::class) as $method) {
            if ($method->name->toString() !== $function->getName() || $method->getStartLine() > $function->getStartLine()
                || $method->name->getStartLine() < $function->getStartLine()) {
                continue;
            }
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
