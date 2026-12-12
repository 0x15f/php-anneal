<?php

declare(strict_types=1);

namespace Elide\Runtime;

use Closure;
use ReflectionFunction;
use WeakMap;

/** Weak metadata cache: no service, container or binding closure is retained. */
final class BindingRecipe
{
    private static ?WeakMap $recipes = null;

    public static function matches(Closure $closure, string $abstract, string $concrete, array $source): bool
    {
        self::$recipes ??= new WeakMap;
        $recipe = self::$recipes[$closure] ?? null;
        if ($recipe === null) {
            $function = new ReflectionFunction($closure);
            $captured = $function->getStaticVariables();
            $recipe = self::$recipes[$closure] = $function->getFileName() === DefinitionPlan::frameworkFile($source['file'])
                && $function->getStartLine() >= $source['start'] && $function->getEndLine() <= $source['end']
                && $function->getClosureScopeClass()?->getName() === 'Illuminate\\Container\\Container'
                && array_keys($captured) === ['abstract', 'concrete']
                && is_string($captured['abstract']) && is_string($captured['concrete'])
                ? [$captured['abstract'], $captured['concrete']] : [];
        }

        return $recipe !== [] && $recipe[0] === $abstract && $recipe[1] === $concrete;
    }
}
