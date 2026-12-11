<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Contracts\Container\SelfBuilding;
use ReflectionClass;

/** Warm the actual SDK call site once; never construct a disposable service. */
final class BuildHelperPlan
{
    public static bool $warmed = false;

    public static function completed(string $concrete, bool $attributes = false): void
    {
        // The proven SDK body runs is_a for every instantiable string target.
        // A custom notInstantiable hook can return without reaching that call.
        if (! self::$warmed && class_exists($concrete, false) && (new ReflectionClass($concrete))->isInstantiable()) {
            self::$warmed = true;
            if ($attributes && ! function_exists('Illuminate\\Container\\is_a') && ! is_a($concrete, SelfBuilding::class, true) && (new ReflectionClass($concrete))->getAttributes() !== []) {
                ClassAttributePlan::warm();
            }
        }
    }
}
