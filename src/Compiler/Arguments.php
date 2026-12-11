<?php

declare(strict_types=1);

namespace Anneal\Compiler;

use PhpParser\Node;

final class Arguments
{
    /** Preserve the argument array seen by magic dispatch; retain unpacking dynamically. */
    public static function pack(array $arguments): ?Node\Expr\Array_
    {
        $items = [];
        $names = [];
        foreach ($arguments as $argument) {
            if (! $argument instanceof Node\Arg || $argument->unpack || $argument->byRef) {
                return null;
            }
            $name = $argument->name?->toString();
            if ($name !== null && isset($names[$name])) {
                return null;
            }
            if ($name !== null) {
                $names[$name] = true;
            }
            $items[] = new Node\ArrayItem($argument->value, $name === null ? null : new Node\Scalar\String_($name));
        }

        return new Node\Expr\Array_($items, ['kind' => Node\Expr\Array_::KIND_SHORT]);
    }
}
