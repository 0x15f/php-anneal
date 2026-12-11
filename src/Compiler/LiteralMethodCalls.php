<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use LogicException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

/** Lower exact method names without changing the receiver, arguments or native call frame. */
final class LiteralMethodCalls
{
    public static function specialize(Node\Stmt\ClassMethod $method, string $receiver, array $names): int
    {
        if ($method->stmts === null || $names === []) {
            return 0;
        }
        $count = 0;
        $nodes = (new NodeTraverser(new CloningVisitor, new class($receiver, $names, $count) extends NodeVisitorAbstract
        {
            public function __construct(private string $receiver, private array $names, private int &$count) {}

            private function arguments(array $arguments): bool
            {
                foreach ($arguments as $argument) {
                    if (! $argument instanceof Node\Arg) {
                        return false;
                    }
                    if ($argument->value instanceof Node\Expr\Variable && is_string($argument->value->name)) {
                        continue;
                    }
                    $value = $argument->value;
                    if ($value instanceof Node\Expr\FuncCall && $value->name instanceof Node\Name && $value->name->toString() === 'array_values'
                        && count($value->args) === 1 && $value->args[0] instanceof Node\Arg && ! $value->args[0]->unpack
                        && $value->args[0]->value instanceof Node\Expr\Variable && is_string($value->args[0]->value->name)) {
                        continue;
                    }
                    if (! $argument->unpack || ! $value instanceof Node\Expr\Array_) {
                        return false;
                    }
                    foreach ($value->items as $item) {
                        if ($item->key !== null || $item->unpack || $item->byRef || ! $item->value instanceof Node\Expr\Variable || ! is_string($item->value->name)) {
                            return false;
                        }
                    }
                }

                return true;
            }

            public function leaveNode(Node $node): ?Node
            {
                if (! $node instanceof Node\Expr\MethodCall || ! $node->var instanceof Node\Expr\Variable || $node->var->name !== $this->receiver
                    || ! $node->name instanceof Node\Expr\Variable || $node->name->name !== 'method' || $node->isFirstClassCallable() || ! $this->arguments($node->args)) {
                    return null;
                }
                $arms = [];
                foreach ($this->names as $name) {
                    $call = (new NodeTraverser(new CloningVisitor))->traverse([$node])[0];
                    if (! $call instanceof Node\Expr\MethodCall) {
                        throw new LogicException('Literal method call clone is invalid.');
                    }
                    $call->name = new Node\Identifier($name);
                    $arms[] = new Node\MatchArm([new Node\Scalar\String_($name)], $call);
                }
                $arms[] = new Node\MatchArm(null, $node);
                $this->count++;

                return new Node\Expr\Match_(clone $node->name, $arms);
            }
        }))->traverse($method->stmts);
        if ($count !== 1) {
            return $count;
        }
        $method->stmts = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Stmt) {
                throw new LogicException('Literal method dispatch contains a non-statement.');
            }
            $method->stmts[] = $node;
        }

        return $count;
    }
}
