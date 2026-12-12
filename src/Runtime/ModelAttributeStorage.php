<?php

declare(strict_types=1);

namespace Elide\Runtime;

use ReflectionException;
use ReflectionProperty;

/** Inspect declaration storage without invoking an unset model property's magic. */
final class ModelAttributeStorage
{
    private static array $properties = [];

    public static function initialized(object $model): bool
    {
        $class = \get_class($model);
        if (! isset(self::$properties[$class])) {
            $properties = [];
            try {
                foreach (['attributes', 'classCastCache', 'attributeCastCache', 'casts', 'incrementing', 'primaryKey', 'keyType'] as $name) {
                    $property = new ReflectionProperty($class, $name);
                    if ($property->isStatic()) {
                        return false;
                    }
                    $properties[] = $property;
                }
            } catch (ReflectionException) {
                return false;
            }
            self::$properties[$class] = $properties;
        }
        foreach (self::$properties[$class] as $property) {
            if (! $property->isInitialized($model)) {
                return false;
            }
        }

        return true;
    }
}
