<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use ReflectionClass;

/** Class/storage metadata only; configuration values are never cached. */
final class ConfigStorage
{
    public static function accepts(object $repository, array $arr): bool
    {
        if (! DefinitionPlan::accepts('Illuminate\\Support\\Arr', $arr)) {
            return false;
        }
        $class = new ReflectionClass($repository);
        if ($class->hasMethod('__get') || $class->hasMethod('__isset') || ! $class->hasProperty('items')) {
            return false;
        }
        $property = $class->getProperty('items');

        return $property->getDeclaringClass()->getName() === 'Illuminate\\Config\\Repository'
            && ! $property->isStatic()
            && (! method_exists($property, 'getHooks') || $property->getHooks() === []);
    }
}
