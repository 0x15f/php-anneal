<?php

declare(strict_types=1);

namespace Elide\Runtime;

use ReflectionClass;

/** Receiver declarations only; callback maps and service objects are never retained. */
final class ContainerCallbackPolicy
{
    public static function accepts(object $container, array $definition): bool
    {
        $owner = 'Illuminate\\Container\\Container';
        if (! DefinitionPlan::accepts($owner, $definition)) {
            return false;
        }
        $class = new ReflectionClass($container);
        if ($class->hasMethod('__isset') || ($class->hasMethod('__get') && $class->getMethod('__get')->getDeclaringClass()->getName() !== $owner)) {
            return false;
        }
        foreach (['fireResolvingCallbacks', 'fireAfterResolvingCallbacks', 'getCallbacksForType', 'fireCallbackArray'] as $name) {
            if ($class->getMethod($name)->getDeclaringClass()->getName() !== $owner) {
                return false;
            }
        }
        foreach (['globalResolvingCallbacks', 'resolvingCallbacks', 'globalAfterResolvingCallbacks', 'afterResolvingCallbacks'] as $name) {
            if (! $class->hasProperty($name)) {
                return false;
            }
            $property = $class->getProperty($name);
            if ($property->getDeclaringClass()->getName() !== $owner || $property->isPrivate() || $property->isStatic()
                || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return false;
            }
        }

        return true;
    }
}
