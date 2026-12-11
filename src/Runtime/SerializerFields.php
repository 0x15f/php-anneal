<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Support\DataClass;

final class SerializerFields
{
    public static function snapshot(DataClass $metadata, array $fields, array $definitions): ?array
    {
        return self::accepts($definitions) ? self::capture($metadata, $fields) : null;
    }

    /** PHP class declarations are immutable; generated plans may cache only this proof. */
    public static function accepts(array $definitions): bool
    {
        foreach ($definitions as $class => $expected) {
            if (! class_exists($class, false) || ! DefinitionPlan::accepts($class, $expected)) {
                return false;
            }
        }

        return true;
    }

    /** Requires an accepted Collection/DataClass definition; inspect live field order each time. */
    public static function capture(DataClass $metadata, array $fields): ?array
    {
        if ($metadata::class !== DataClass::class) {
            return null;
        }
        if ($metadata->properties::class !== Collection::class) {
            return null;
        }
        $properties = $metadata->properties->all();
        if (array_keys($properties) !== $fields) {
            return null;
        }
        // The unrolled body consumes the same live property objects as the native iterator.
        // Their classes and names need no extra constraints or preliminary reads.

        return $properties;
    }

    /** The opt-in contract excludes adding functions inside vendor helper namespaces. */
    public static function assertHelpers(): void
    {
        if (function_exists('Spatie\\LaravelData\\Concerns\\config')
            || function_exists('Spatie\\LaravelData\\Resolvers\\array_key_exists')
            || function_exists('Spatie\\LaravelData\\Resolvers\\array_merge')) {
            throw new \LogicException('The data.native contract requires stock vendor helper namespaces.');
        }
    }
}
