<?php

declare(strict_types=1);

namespace Elide\Compiler;

use PhpParser\Node;

/** Partial applications create callables; only ordinary calls may be lowered as invocations. */
final class CallSyntax
{
    public static function ordinary(Node\Expr\CallLike $call): bool
    {
        // Checking the stable Arg type also supports parser versions predating
        // ArgPlaceholder and isPartialFunctionApplication().
        foreach ($call->getRawArgs() as $argument) {
            if (! $argument instanceof Node\Arg) {
                return false;
            }
        }

        return true;
    }
}
