<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use Anneal\Diagnostic;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/** Explicit semantic opt-in: bypasses facade mocks and Connection::raw overrides. */
final class RawExpressionPass extends NodeVisitorAbstract
{
    public array $diagnostics = [];

    public function __construct(private readonly string $file, private readonly bool $enabled) {}

    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof Node\Expr\StaticCall || ! $node->class instanceof Node\Name
            || $node->class->toString() !== 'Illuminate\\Support\\Facades\\DB'
            || ! $node->name instanceof Node\Identifier || strtolower($node->name->toString()) !== 'raw'
            || $node->isFirstClassCallable()) {
            return null;
        }
        if (! $this->enabled || count($node->args) !== 1 || $node->args[0]->unpack || $node->args[0]->name !== null) {
            $this->diagnostics[] = new Diagnostic('raw', 'fallback', 'DB::raw',
                'Requires the db.raw intrinsic contract and one positional argument.', $this->file, $node->getStartLine());

            return null;
        }
        $this->diagnostics[] = new Diagnostic('raw', 'compiled', 'DB::raw',
            'Opted-in native Expression intrinsic; no database connection selection or facade mocking.', $this->file, $node->getStartLine());

        return new Node\Expr\New_(new Node\Name\FullyQualified('Illuminate\\Database\\Query\\Expression'), $node->args, $node->getAttributes());
    }
}
