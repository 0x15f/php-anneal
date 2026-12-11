<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\ParserFactory;
use UnexpectedValueException;

final class GeneratedSyntax
{
    /** @return list<Stmt> */
    public static function statements(array $nodes): array
    {
        $statements = [];
        foreach ($nodes as $node) {
            if (! $node instanceof Stmt) {
                throw new UnexpectedValueException('Compiler emitted a non-statement in a method body.');
            }
            $statements[] = $node;
        }

        return $statements;
    }

    public static function method(string $source): ClassMethod
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php class Generated { '.$source.' }');
        $class = $nodes[0] ?? null;
        $method = $class instanceof Class_ ? ($class->stmts[0] ?? null) : null;
        if (! $method instanceof ClassMethod) {
            throw new UnexpectedValueException('Compiler emitted an invalid method template.');
        }

        return $method;
    }
}
