<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;

/** Keep fallback scope, argument evaluation and reference binding at the original call site. */
final class GuardedCall
{
    public static function definition(string $class, string $owner, string $constant, bool $autoload = true): Node\Expr
    {
        $guard = new Node\Expr\AssignOp\Coalesce(
            new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified($owner), strtolower($constant)),
            new Node\Expr\StaticCall(new Node\Name\FullyQualified('Anneal\\Runtime\\DefinitionPlan'), 'accepts', [
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($class), 'class')),
                new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($owner), $constant)),
            ]),
        );
        if (! $autoload) {
            return new Node\Expr\BinaryOp\BooleanAnd(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('class_exists'), [
                    new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($class), 'class')),
                    new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('false'))),
                ]), $guard,
            );
        }

        return $guard;
    }

    public static function wrap(Node\Expr\MethodCall $original, array $paths): Node\Expr
    {
        if (! $original->var instanceof Node\Expr\Variable || ! is_string($original->var->name)) {
            throw new \LogicException('Guarded dispatch requires a simple receiver variable.');
        }
        $fallback = (new NodeTraverser(new CloningVisitor))->traverse([$original])[0];
        if (! $fallback instanceof Node\Expr\MethodCall) {
            throw new \LogicException('Compiler lost the fallback method call while cloning it.');
        }
        $fallback->setAttribute('annealFallback', true);
        $expression = $fallback;
        foreach (array_reverse($paths) as $path) {
            $receiver = clone $original->var;
            $condition = new Node\Expr\BinaryOp\BooleanAnd(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_object'), [new Node\Arg(
                    new Node\Expr\BinaryOp\Coalesce($receiver, new Node\Expr\ConstFetch(new Node\Name('null'))),
                )]),
                new Node\Expr\BinaryOp\Identical(
                    new Node\Expr\ClassConstFetch(clone $receiver, 'class'),
                    new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($path['class']), 'class'),
                ),
            );
            if (isset($path['guard'])) {
                $condition = new Node\Expr\BinaryOp\BooleanAnd($condition, $path['guard']);
            }
            $expression = new Node\Expr\Ternary($condition, $path['call'], $expression, $original->getAttributes());
        }

        return $expression;
    }
}
