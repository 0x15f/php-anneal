<?php

declare(strict_types=1);

namespace Anneal\Profiling;

use Closure;
use ReflectionFunction;

/** Describe the requested callable without autoloading targets or inspecting captured values. */
final class CallbackName
{
    public static function of(mixed $callback, mixed $defaultMethod = null, ?string $root = null): string
    {
        if ($callback instanceof Closure) {
            $reflection = new ReflectionFunction($callback);
            $file = $reflection->getFileName();
            if ($file === false) {
                return 'closure:internal';
            }
            $location = $root !== null && str_starts_with($file, $root.'/') ? substr($file, strlen($root) + 1) : basename($file);

            return 'closure:'.$location.':'.$reflection->getStartLine();
        }
        if (is_array($callback) && count($callback) === 2 && isset($callback[0], $callback[1]) && is_string($callback[1])) {
            if (is_object($callback[0])) {
                return 'method:'.get_debug_type($callback[0]).'::'.self::descriptor($callback[1]);
            }
            if (is_string($callback[0])) {
                return 'method:'.self::descriptor($callback[0]).'::'.self::descriptor($callback[1]);
            }
        }
        if (is_string($callback)) {
            if (is_string($defaultMethod) && $defaultMethod !== '' && $defaultMethod !== '0') {
                return 'factory:'.self::descriptor($callback).'::'.self::descriptor($defaultMethod);
            }

            // Leave aliases, implicit invokables, static strings and functions unresolved.
            return 'string:'.self::descriptor($callback);
        }
        if (is_object($callback)) {
            return 'invokable:'.get_debug_type($callback);
        }

        return 'unsupported:'.get_debug_type($callback);
    }

    /** PHP embeds source paths after a NUL in generated anonymous-class identifiers. */
    private static function descriptor(string $name): string
    {
        $separator = strpos($name, "\0");

        return $separator === false ? $name : substr($name, 0, $separator);
    }
}
