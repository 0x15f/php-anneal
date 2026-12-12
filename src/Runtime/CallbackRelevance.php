<?php

declare(strict_types=1);

namespace Elide\Runtime;

/** Read live callback keys; never cache callbacks, objects, or type relationships. */
final class CallbackRelevance
{
    public static function unrelated($abstract, $object, array $resolving, array $after): bool
    {
        if (! \is_object($object)) {
            return false;
        }
        foreach ($resolving as $type => $_) {
            // Malformed keys retain the native short-circuit and error behavior.
            if (! \is_string($type) || $type === $abstract || $object instanceof $type) {
                return false;
            }
        }
        foreach ($after as $type => $_) {
            if (! \is_string($type) || $type === $abstract || $object instanceof $type) {
                return false;
            }
        }

        return true;
    }
}
