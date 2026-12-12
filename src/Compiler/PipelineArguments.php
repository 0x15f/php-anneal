<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/** Elide empty parameter merges only under the explicit stock-helper contract. */
final class PipelineArguments
{
    public static function specialize(Node\Stmt\Class_ $pipeline): bool
    {
        $carry = $pipeline->getMethod('carry');
        if ($carry === null || $carry->stmts === null) {
            return false;
        }
        $printer = new Standard;
        $expected = GeneratedSyntax::method('public function call() { return array_merge([$passable, $stack], $parameters); }')->stmts[0];
        $replacement = GeneratedSyntax::method('public function call() { return $parameters === [] ? [$passable, $stack] : array_merge([$passable, $stack], $parameters); }')->stmts[0];
        if (! $expected instanceof Node\Stmt\Return_ || ! $expected->expr instanceof Node\Expr
            || ! $replacement instanceof Node\Stmt\Return_ || ! $replacement->expr instanceof Node\Expr) {
            return false;
        }
        $count = 0;
        $statements = (new NodeTraverser(new class($printer, $printer->prettyPrintExpr($expected->expr), $replacement->expr, $count) extends NodeVisitorAbstract
        {
            public function __construct(private Standard $printer, private string $expected, private Node\Expr $replacement, private int &$count) {}

            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof Node\Expr\FuncCall && $this->printer->prettyPrintExpr($node) === $this->expected) {
                    $this->count++;

                    return $this->replacement;
                }

                return null;
            }
        }))->traverse($carry->stmts);
        $carry->stmts = [];
        foreach ($statements as $statement) {
            if (! $statement instanceof Node\Stmt) {
                throw new \LogicException('Pipeline argument packing contains a non-statement.');
            }
            $carry->stmts[] = $statement;
        }

        return $count > 0;
    }
}
