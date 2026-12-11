<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Foundation\Application;
use ReflectionClass;
use ReflectionMethod;

/** Cache method/storage definitions only. All service, binding and callback state stays live. */
final class ResolutionPolicy
{
    public static function accepts(object $container, array $expected): bool
    {
        if (! DefinitionPlan::accepts('Illuminate\\Container\\Container', $expected['definition'])) {
            return false;
        }
        if ($container instanceof Application
            && ($expected['application_definition'] === [] || ! DefinitionPlan::accepts('Illuminate\\Foundation\\Application', $expected['application_definition']))) {
            return false;
        }
        $class = new ReflectionClass($container);
        $resolver = $class->getMethod('resolve')->getDeclaringClass();
        $parent = $resolver->getParentClass();
        $owner = $container instanceof Application ? Application::class : 'Illuminate\\Container\\Container';
        if ($parent === false || $parent->getMethod('resolve')->getDeclaringClass()->getName() !== $owner) {
            return false;
        }
        if ($class->hasMethod('__isset')) {
            return false;
        }
        foreach ($expected['methods'] as $name) {
            if ((new ReflectionMethod($container, $name))->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return false;
            }
        }
        foreach ($expected['properties'] as $name) {
            $property = $class->getProperty($name);
            if ($property->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container'
                || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return false;
            }
        }

        return true;
    }
}
