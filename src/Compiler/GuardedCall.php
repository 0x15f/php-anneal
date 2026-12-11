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
            $guard = new Node\Expr\BinaryOp\BooleanAnd(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('class_exists'), [
                    new Node\Arg(new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($class), 'class')),
                    new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('false'))),
                ]), $guard,
            );
        }

        // Definition checks do not mutate the caller's receiver binding.
        $guard->setAttribute('annealStableReceiverGuard', true);

        return $guard;
    }

    public static function wrap(Node\Expr\MethodCall $original, array $paths): Node\Expr
    {
        if (! $original->var instanceof Node\Expr\Variable || ! is_string($original->var->name)) {
            throw new \LogicException('Guarded dispatch requires a simple receiver variable.');
        }
        $receiver = $original->var;
        $fallback = (new NodeTraverser(new CloningVisitor))->traverse([$original])[0];
        if (! $fallback instanceof Node\Expr\MethodCall) {
            throw new \LogicException('Compiler lost the fallback method call while cloning it.');
        }
        $fallback->setAttribute('annealFallback', true);
        if (count($paths) >= 4 && count(array_unique(array_column($paths, 'class'))) === count($paths)
            && array_filter($paths, static fn ($path) => isset($path['guard']) && ! $path['guard']->getAttribute('annealStableReceiverGuard', false)) === []) {
            $first = array_shift($paths);
            $arms = [];
            foreach ($paths as $path) {
                $call = isset($path['guard'])
                    ? new Node\Expr\Ternary($path['guard'], $path['call'], $fallback)
                    : $path['call'];
                $arms[] = new Node\MatchArm([new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($path['class']), 'class')], $call);
            }
            $arms[] = new Node\MatchArm(null, $fallback);

            $lookup = new Node\Expr\Ternary(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_object'), [new Node\Arg(
                    new Node\Expr\BinaryOp\Coalesce(clone $receiver, new Node\Expr\ConstFetch(new Node\Name('null'))),
                )]),
                new Node\Expr\Match_(new Node\Expr\ClassConstFetch(clone $receiver, 'class'), $arms),
                $fallback, $original->getAttributes(),
            );

            return new Node\Expr\Ternary(self::condition($receiver, $first), $first['call'], $lookup, $original->getAttributes());
        }
        $expression = $fallback;
        foreach (array_reverse($paths) as $path) {
            $condition = self::condition($receiver, $path);
            $expression = new Node\Expr\Ternary($condition, $path['call'], $expression, $original->getAttributes());
        }

        return $expression;
    }

    private static function condition(Node\Expr\Variable $receiver, array $path): Node\Expr
    {
        $condition = new Node\Expr\BinaryOp\BooleanAnd(
            new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_object'), [new Node\Arg(
                new Node\Expr\BinaryOp\Coalesce(clone $receiver, new Node\Expr\ConstFetch(new Node\Name('null'))),
            )]),
            new Node\Expr\BinaryOp\Identical(
                new Node\Expr\ClassConstFetch(clone $receiver, 'class'),
                new Node\Expr\ClassConstFetch(new Node\Name\FullyQualified($path['class']), 'class'),
            ),
        );
        if (isset($path['guard'])) {
            $condition = new Node\Expr\BinaryOp\BooleanAnd($condition, $path['guard']);
        }

        return $condition;
    }
}
