<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Closure;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Resolvers\TransformedDataResolver;
use Spatie\LaravelData\Resolvers\VisibleDataFieldsResolver;
use Spatie\LaravelData\Support\DataClass;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataContainer;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\DataStructureProperty;
use Spatie\LaravelData\Support\LazyDataStructureProperty;
use Spatie\LaravelData\Support\Transformation\GlobalTransformersCollection;

/** Read effective native policy on every call; retain neither services nor metadata decisions. */
final class SerializerPolicy
{
    private static ?Closure $resolver = null;

    private static ?Closure $dependencies = null;

    private static ?Closure $cached = null;

    private static ?Closure $selection = null;

    public static function config(): ?DataConfig
    {
        // Resolving a cold factory here would run it before the native context snapshot.
        self::$resolver ??= Closure::bind(static fn (DataContainer $container) => $container->transformedDataResolver, null, DataContainer::class);
        $resolver = (self::$resolver)(DataContainer::get());
        if ($resolver === null || $resolver::class !== TransformedDataResolver::class) {
            return null;
        }
        self::$dependencies ??= Closure::bind(static fn (TransformedDataResolver $resolver): array => [$resolver->dataConfig, $resolver->visibleDataFieldsResolver], null, TransformedDataResolver::class);
        [$config, $visible] = (self::$dependencies)($resolver);
        if ($config::class !== DataConfig::class || $visible::class !== VisibleDataFieldsResolver::class
            || $config->transformers::class !== GlobalTransformersCollection::class) {
            return null;
        }

        return $config;
    }

    public static function accepts(DataConfig $config, string $class, array $fields, array $values): bool
    {
        // Cold metadata and lazy field callbacks execute through the original pipeline.
        self::$cached ??= Closure::bind(static fn (DataConfig $config, string $class) => $config->dataClasses[$class] ?? null, null, DataConfig::class);
        $metadata = (self::$cached)($config, $class);
        if ($metadata === null) {
            return false;
        }
        if ($metadata::class !== DataClass::class || $metadata->properties::class !== Collection::class) {
            return false;
        }
        $structure = $metadata->transformationFields;
        if ($structure::class !== DataStructureProperty::class && $structure::class !== LazyDataStructureProperty::class) {
            return false;
        }
        self::$selection ??= Closure::bind(static fn (DataStructureProperty $fields) => $fields->resolved ?? null, null, DataStructureProperty::class);
        $selected = (self::$selection)($structure);
        if (! is_array($selected) || array_keys($selected) !== $fields) {
            return false;
        }
        foreach ($selected as $context) {
            if ($context !== null && $context !== true) {
                return false;
            }
        }
        $properties = $metadata->properties->all();
        if (array_keys($properties) !== $fields) {
            return false;
        }
        foreach ($fields as $name) {
            $property = $properties[$name];
            if ($property::class !== DataProperty::class || $property->name !== $name
                || $property->hidden || $property->outputMappedName || $property->transformer !== null
                || ! $property->type->kind->isNonDataRelated()
                || ($values[$name] !== null && $config->transformers->findTransformerForValue($values[$name]) !== null)) {
                return false;
            }
        }

        return true;
    }
}
