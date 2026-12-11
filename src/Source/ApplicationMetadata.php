<?php

declare(strict_types=1);

namespace Anneal\Source;

use Illuminate\Container\Container;
use ReflectionFunction;
use ReflectionMethod;

/** Describe registration recipes without resolving or serializing services. */
final class ApplicationMetadata
{
    public static function capture(object $container): array
    {
        if (! $container instanceof Container) {
            throw new \InvalidArgumentException('Application metadata requires a Laravel container.');
        }
        $roots = [];
        $registrations = [];
        $factoryMethod = new ReflectionMethod(Container::class, 'getClosure');
        foreach ($container->getBindings() as $abstract => $binding) {
            $concrete = $binding['concrete'];
            $recipe = null;
            if ($concrete instanceof \Closure) {
                $closure = new ReflectionFunction($concrete);
                // Only decode Laravel's own normalized class-binding closure.
                // Arbitrary factories may capture credentials/resources: leave them opaque.
                if ($closure->getFileName() === $factoryMethod->getFileName()
                    && $closure->getStartLine() >= $factoryMethod->getStartLine()
                    && $closure->getEndLine() <= $factoryMethod->getEndLine()) {
                    $captured = $closure->getStaticVariables();
                    if (isset($captured['concrete']) && is_string($captured['concrete'])) {
                        $recipe = $captured['concrete'];
                    }
                }
            } elseif (is_string($concrete)) {
                $recipe = $concrete;
            }
            if ($recipe !== null && class_exists($recipe)) {
                $roots[] = $recipe;
            }
            $registrations[$abstract] = ['recipe' => $recipe, 'shared' => $container->isShared($abstract),
                'kind' => $recipe === null ? 'opaque-factory' : 'class'];
        }
        ksort($registrations);

        return ['classes' => array_values(array_unique($roots)), 'registrations' => $registrations];
    }
}
