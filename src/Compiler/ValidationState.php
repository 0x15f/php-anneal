<?php

declare(strict_types=1);

namespace Elide\Compiler;

use ReflectionClass;

/** Validation recipes require ordinary reads and writes of the SDK's state. */
final class ValidationState
{
    public static function plain(ReflectionClass $validator): bool
    {
        foreach ($validator->getProperties() as $property) {
            if (method_exists($property, 'getHooks') && $property->getHooks() !== []) {
                return false;
            }
        }

        return true;
    }
}
