<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Foundation\Application;
use ReflectionClass;

final class GraphPolicy
{
    public static function accepts(object $container, array $policy): bool
    {
        if (! DefinitionPlan::accepts('Illuminate\\Container\\Container', $policy['container'])) {
            return false;
        }
        $class = new ReflectionClass($container);
        foreach (['__get', '__isset'] as $magic) {
            if ($class->hasMethod($magic) && ($magic === '__isset' || $class->getMethod($magic)->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container')) {
                return false;
            }
        }
        if ($class->getMethod('build')->getFileName() !== $policy['build_file']) {
            return false;
        }
        foreach ($policy['methods'] as $method) {
            if ($class->getMethod($method)->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container') {
                return false;
            }
        }
        $application = $container instanceof Application;
        $owner = $application ? 'Illuminate\\Foundation\\Application' : 'Illuminate\\Container\\Container';
        foreach (['make', 'resolve'] as $method) {
            if ($class->getMethod($method)->getDeclaringClass()->getName() !== $owner) {
                return false;
            }
        }
        if ($application) {
            if ($policy['application'] === [] || ! DefinitionPlan::accepts($owner, $policy['application'])) {
                return false;
            }
            foreach (['loadDeferredProviderIfNeeded', 'isDeferredService'] as $method) {
                if ($class->getMethod($method)->getDeclaringClass()->getName() !== $owner) {
                    return false;
                }
            }
            $property = $class->getProperty('deferredServices');
            if ($property->getDeclaringClass()->getName() !== $owner || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return false;
            }
        }
        foreach ($policy['properties'] as $property) {
            $reflection = $class->getProperty($property);
            if ($reflection->isPrivate() || $reflection->isStatic() || $reflection->getDeclaringClass()->getName() !== 'Illuminate\\Container\\Container'
                || (method_exists($reflection, 'getHooks') && $reflection->getHooks() !== [])) {
                return false;
            }
        }

        return true;
    }
}
