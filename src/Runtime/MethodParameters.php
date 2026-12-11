<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Closure;
use Illuminate\Container\BoundMethod;
use ReflectionParameter;

/** Delegate attributed parameters without changing the framework's called scope or reflection identities. */
final class MethodParameters
{
    private static ?Closure $delegate = null;

    public static function append($container, ReflectionParameter $parameter, array &$parameters, array &$dependencies): void
    {
        self::$delegate ??= Closure::bind(static function ($container, $parameter, array &$parameters, array &$dependencies): void {
            BoundMethod::addDependencyForCallParameter($container, $parameter, $parameters, $dependencies);
        }, null, BoundMethod::class);
        (self::$delegate)($container, $parameter, $parameters, $dependencies);
    }
}
