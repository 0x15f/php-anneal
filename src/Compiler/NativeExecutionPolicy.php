<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Syntax;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionMethod;

/** Method digests also require an inert lexical execution context. */
final class NativeExecutionPolicy
{
    public static function method(ReflectionMethod $method): bool
    {
        $file = $method->getFileName();
        if ($file === false || ! is_file($file)) {
            return false;
        }
        $nodes = Syntax::file($file);
        $finder = new NodeFinder;
        if ($finder->findFirst($nodes, static fn (Node $node) => $node instanceof Node\Expr\Include_ || $node instanceof Node\Expr\Eval_
            || $node instanceof Node\Stmt\HaltCompiler || ($node instanceof Node\Stmt\Class_ && $node->isAnonymous())) !== null) {
            return false;
        }
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Declare_::class) as $declaration) {
            $entry = $declaration->declares[0] ?? null;
            if ($declaration->stmts !== null || count($declaration->declares) !== 1 || $entry === null
                || $entry->key->toString() !== 'strict_types' || ! $entry->value instanceof Node\Scalar\Int_
                || ! in_array($entry->value->value, [0, 1], true)) {
                return false;
            }
        }

        return true;
    }
}
