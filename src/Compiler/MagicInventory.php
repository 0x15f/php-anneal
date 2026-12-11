<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Broad coverage ledger; unresolved dynamic behavior never disappears silently. */
final class MagicInventory extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public function __construct(private readonly string $file) {}

    public function enterNode(Node $node): null
    {
        $family = null;
        $symbol = null;
        $reason = '';
        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            $symbol = $node->name instanceof Node\Identifier ? $node->name->toString() : '{dynamic}';
            $family = match ($symbol) {
                'macro', 'mixin', 'hasMacro', 'flushMacros' => 'macros',
                'toArray', 'transform', 'from', 'collect' => 'serialization',
                'bind', 'singleton', 'scoped', 'make', 'makeWith', 'when', 'extend' => 'container-calls',
                default => 'instance-dispatch',
            };
            $reason = 'Receiver type and runtime extension behavior require further proof; original call retained.';
        } elseif ($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch) {
            $family = 'properties';
            $symbol = $node->name instanceof Node\Identifier ? $node->name->toString() : '{dynamic}';
            $reason = 'Attribute/cast/relation or ordinary-property semantics remain with the original receiver.';
        } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $symbol = $node->name->toString();
            if (in_array($symbol, ['app', 'resolve', 'config', 'collect', 'event', 'dispatch', 'view'], true)) {
                $family = 'helpers';
                $reason = 'Helper binding/context semantics retained until an applicable specialization is proven.';
            }
        } elseif ($node instanceof Node\Stmt\ClassMethod && in_array($node->name->toString(),
            ['__call', '__callStatic', '__get', '__set', '__isset', '__unset', '__invoke', '__serialize', '__unserialize', '__toString'], true)) {
            $family = 'magic-definitions';
            $symbol = $node->name->toString();
            $reason = 'User-defined magic remains executable; specialization requires typed call sites.';
        }
        if ($family !== null) {
            $this->diagnostics[] = new Diagnostic($family, 'dynamic', $symbol, $reason, $this->file, $node->getStartLine());
        }

        return null;
    }
}
