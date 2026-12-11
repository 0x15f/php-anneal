<?php

declare(strict_types=1);

namespace Anneal\Runtime;

/** Cache declared type relationships only, never callback maps or closures. */
final class PureCallbacks
{
    private static array $relationships = [];

    /** The generated caller has already proved all class names are loaded. */
    public static function irrelevant(array $callbacks, array $classes, string $plan): bool
    {
        foreach ($callbacks as $type => $_) {
            if (! is_string($type)) {
                return false;
            }
            $matches = self::$relationships[$plan][$type] ?? null;
            if ($matches === null) {
                // Unknown names cannot match the loaded graph. Check again on
                // every call: a later class_alias can make the type relevant.
                if (! class_exists($type, false) && ! interface_exists($type, false)) {
                    continue;
                }
                $matches = false;
                foreach ($classes as $class) {
                    if ($type === $class || is_a($class, $type, true)) {
                        $matches = true;
                        break;
                    }
                }
                self::$relationships[$plan][$type] = $matches;
            }
            if ($matches) {
                return false;
            }
        }

        return true;
    }
}
