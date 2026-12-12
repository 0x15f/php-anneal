<?php

declare(strict_types=1);

namespace Elide\Runtime;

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
        if ($callback->getDeclaringClass()->getName() !== $policy['owner'] || $callback->getFileName() !== DefinitionPlan::frameworkFile($policy['file'])) {
            return false;
        }
        foreach ($policy['guards'] as $method) {
            if ((new ReflectionMethod($container, $method))->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return false;
            }
        }

        if (($policy['storage'] ?? []) !== []) {
            $class = new \ReflectionClass($container);
            if ($class->hasMethod('__isset') || ($class->hasMethod('__get') && $class->getMethod('__get')->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container')) {
                return false;
            }
            foreach ($policy['storage'] as $name) {
                if (! $class->hasProperty($name)) {
                    return false;
                }
                $property = $class->getProperty($name);
                if ($property->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container' || $property->isPrivate() || $property->isStatic()
                    || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                    return false;
                }
            }
        }

        return true;
    }
}
