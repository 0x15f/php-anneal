<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use ReflectionMethod;

/** Class metadata only: no container instances or callback state are retained. */
final class AttributeCallbacks
{
    public static function stock(object $container, array $policy): bool
    {
        if ($policy === []) {
            return false;
        }
        $callback = new ReflectionMethod($container, 'fireAfterResolvingAttributeCallbacks');
        if ($callback->getDeclaringClass()->getName() !== $policy['owner'] || $callback->getFileName() !== $policy['file']) {
            return false;
        }
        foreach ($policy['guards'] as $method) {
            if ((new ReflectionMethod($container, $method))->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return false;
            }
        }

        return true;
    }
}
