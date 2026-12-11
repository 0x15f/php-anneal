<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Closure;
use WeakMap;

final class MacroRegistry
{
    private static ?WeakMap $recipes = null;

    public static function register(string $class, string $name, Closure $macro, string $recipe): void
    {
        $class::macro($name, $macro);
        self::$recipes ??= new WeakMap;
        self::$recipes[$macro] = $recipe;
    }

    public static function recipe(mixed $macro): ?string
    {
        return $macro instanceof Closure ? (self::$recipes[$macro] ?? null) : null;
    }
}
