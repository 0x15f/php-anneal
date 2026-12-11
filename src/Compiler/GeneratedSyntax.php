<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\ParserFactory;
use UnexpectedValueException;

final class GeneratedSyntax
{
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
