<?php

declare(strict_types=1);

namespace Elide\Runtime;

use ReflectionClass;
use ReflectionMethod;

/** Loaded class definitions are immutable; resolving their services remains dynamic. */
final class RouteParameters
{
    private static array $enums = [];

    public static function stock(object $dispatcher, array $expected): bool
    {
        if (! (new ReflectionClass('Illuminate\\Container\\Container'))->hasMethod('fireAfterResolvingAttributeCallbacks')) {
            return false;
        }
        if (! DefinitionPlan::accepts('Illuminate\\Routing\\ControllerDispatcher', $expected)) {
            return false;
        }
        foreach (['resolveMethodDependencies', 'transformDependency', 'alreadyInParameters', 'spliceIntoParameters'] as $method) {
            if ((new ReflectionMethod($dispatcher, $method))->getDeclaringClass()->getName() !== 'Illuminate\\Routing\\ControllerDispatcher') {
                return false;
            }
        }

        return true;
    }

    public static function isEnum(string $class): bool
    {
        return self::$enums[$class] ??= (new ReflectionClass($class))->isEnum();
    }
}
