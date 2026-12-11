<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

final class SourceLocationPass extends NodeVisitorAbstract
{
    public function __construct(private readonly string $file) {}

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Scalar\MagicConst\File || $node instanceof Node\Scalar\MagicConst\Dir) {
            $relative = $node instanceof Node\Scalar\MagicConst\Dir ? dirname($this->file) : $this->file;

            return new Node\Expr\BinaryOp\Concat(
                new Node\Expr\ConstFetch(new Node\Name\FullyQualified('Anneal\\Generated\\PROJECT_ROOT')),
                new Node\Scalar\String_($relative === '.' ? '' : '/'.$relative),
            );
        }
        if ($node instanceof Node\Scalar\MagicConst\Line) {
            return new Node\Scalar\Int_($node->getStartLine());
        }

        return null;
    }
}
