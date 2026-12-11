<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Support\DataClass;
use Spatie\LaravelData\Support\DataProperty;

final class SerializerFields
{
    public static function snapshot(DataClass $metadata, array $fields, array $definitions): ?array
    {
        if ($metadata::class !== DataClass::class) {
            return null;
        }
        foreach ($definitions as $class => $expected) {
            if (! class_exists($class, false) || ! DefinitionPlan::accepts($class, $expected)) {
                return null;
            }
        }
        if ($metadata->properties::class !== Collection::class) {
            return null;
        }
        $properties = $metadata->properties->all();
        if (array_keys($properties) !== $fields) {
            return null;
        }
        foreach ($properties as $name => $property) {
            if (\get_debug_type($property) !== DataProperty::class || $property->name !== $name) {
                return null;
            }
        }

        return $properties;
    }

    /** The opt-in contract excludes adding functions inside vendor helper namespaces. */
    public static function assertHelpers(): void
    {
        foreach (['Spatie\\LaravelData\\Concerns\\config', 'Spatie\\LaravelData\\Resolvers\\array_key_exists', 'Spatie\\LaravelData\\Resolvers\\array_merge'] as $name) {
            if (function_exists($name)) {
                throw new \LogicException('The data.native contract requires stock vendor helper namespaces.');
            }
        }
    }
}
