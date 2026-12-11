<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Contracts\Container\ContextualAttribute;
use ReflectionClass;

/** Metadata only; no attributes, services or containers are retained. */
final class ClassAttributePlan
{
    private static bool $warmed = false;

    private static array $inert = [];

    public static function warm(): void
    {
        self::$warmed = true;
    }

    public static function storage(object $container): bool
    {
        $class = new ReflectionClass($container);
        if ($class->hasMethod('__isset') || ($class->hasMethod('__get') && $class->getMethod('__get')->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container')
            || ! $class->hasProperty('afterResolvingAttributeCallbacks') || ! $class->hasMethod('getCallbacksForType')
            || $class->getMethod('getCallbacksForType')->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
            return false;
        }
        $property = $class->getProperty('afterResolvingAttributeCallbacks');

        return $property->getDeclaringClass()->getName() === 'Illuminate\\Container\\Container'
            && ! $property->isPrivate() && ! $property->isStatic()
            && (! method_exists($property, 'getHooks') || $property->getHooks() === []);
    }

    public static function inert(string $class, array $attributes): bool
    {
        // A native call must first warm the SDK's namespaced is_a call site.
        // Otherwise a later namespace function could bind differently after
        // earlier no-op walks had been removed by generated construction.
        if (! self::$warmed || function_exists('Illuminate\\Container\\is_a')) {
            return false;
        }
        if (isset(self::$inert[$class])) {
            return self::$inert[$class];
        }
        foreach ($attributes as $attribute) {
            if (! class_exists($attribute, false)) {
                return false;
            }
        }
        foreach ($attributes as $attribute) {
            if (is_a($attribute, ContextualAttribute::class, true)) {
                return self::$inert[$class] = false;
            }
        }
        // An unknown marker can later become an alias for an existing contract.
        // Native is_a does not autoload its second operand; do not cache that
        // negative relationship until the marker's symbol has been declared.
        if (interface_exists(ContextualAttribute::class, false)) {
            self::$inert[$class] = true;
        }

        return true;
    }
}
