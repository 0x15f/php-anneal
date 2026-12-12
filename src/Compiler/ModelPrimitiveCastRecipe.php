<?php

declare(strict_types=1);

namespace Elide\Compiler;

use Elide\Source\Metadata;
use Elide\Source\StableClass;
use ReflectionClass;

/** Avoid rebuilding the primary-key cast array for a live, declared primitive cast. */
final class ModelPrimitiveCastRecipe
{
    private const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    private const TYPES = ['int', 'integer', 'bool', 'boolean', 'string', 'real', 'float', 'double'];

    /** Replace only ModelPass's getCasts/getCastType predicate, not its entry/value policies. */
    public static function guard(ReflectionClass $class, string $key, string $cast, bool $stockHelpers, bool $helpersGuarded = false, bool $storageGuarded = false): ?string
    {
        if (! $stockHelpers || ! in_array($cast, self::TYPES, true) || $key === ''
            || ! $class->isSubclassOf(self::MODEL) || ! StableClass::supports($class) || ! self::storageSupported($class)
            || function_exists('Illuminate\\Database\\Eloquent\\Concerns\\array_merge')) {
            return null;
        }
        $defaults = $class->getDefaultProperties();
        if (! is_array($defaults['casts'] ?? null) || ! in_array($key, array_keys($defaults['casts']), true) || ($defaults['casts'][$key] ?? null) !== $cast) {
            return null;
        }
        foreach (['casts', 'castTypeCache', 'primaryKey', 'keyType', 'incrementing'] as $name) {
            if (! $class->hasProperty($name)) {
                return null;
            }
            $property = $class->getProperty($name);
            if ($property->isStatic() !== ($name === 'castTypeCache')
                || ($name === 'castTypeCache' && ! $property->hasDefaultValue())
                || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                return null;
            }
        }
        // Other hooks are rejected by ModelPass too; do not make this predicate a
        // route around that policy when it is used independently by another pass.
        foreach ($class->getProperties() as $property) {
            if (method_exists($property, 'getHooks') && $property->getHooks() !== []) {
                return null;
            }
        }
        foreach (self::protocols() as $name => $source) {
            if (! $class->hasMethod($name) || $class->getMethod($name)->getDeclaringClass()->getName() !== self::MODEL
                || ! NativeMethod::matches(NativeMethod::read(self::MODEL, $name), $source)) {
                return null;
            }
        }
        Metadata::useClass($class);
        $literalKey = var_export($key, true);
        $literalCast = var_export($cast, true);
        $helper = var_export('Illuminate\\Database\\Eloquent\\Concerns\\array_merge', true);

        // Bind getCasts' native helper call on the first eligible read even when
        // the type cache is already warm. A later helper then falls back without
        // changing PHP's first-call binding. Cache only this boolean, not casts.
        // A cold entry still executes native getCastType/autoload/cache writes.
        return ($storageGuarded ? '' : '\\Elide\\Runtime\\ModelAttributeStorage::initialized($this) && ')
            .($helpersGuarded ? '' : '! \\function_exists('.$helper.') && ')
            .'\\is_array($this->casts) && ($this->casts['.$literalKey.'] ?? null) === '.$literalCast
            .' && (! $this->incrementing || \\is_string($this->primaryKey) || \\is_int($this->primaryKey))'
            .' && \\is_array(static::$castTypeCache)'
            .' && ($__elidePrimitiveCastHelpersWarm ??= ($this->getCasts() !== null))'
            .' && (isset(static::$castTypeCache['.$literalCast.'])'
            .' ? static::$castTypeCache['.$literalCast.'] === '.$literalCast
            .' : $this->getCastType('.$literalKey.') === '.$literalCast.')';
    }

    /** Generated child scope and native Model scope must address the same slots. */
    public static function storageSupported(ReflectionClass $class): bool
    {
        $base = new ReflectionClass(self::MODEL);
        foreach (['attributes', 'classCastCache', 'attributeCastCache', 'casts', 'incrementing', 'primaryKey', 'keyType', 'castTypeCache', 'primitiveCastTypes'] as $name) {
            foreach ([$base, $class] as $reflection) {
                if (! $reflection->hasProperty($name)) {
                    return false;
                }
                $property = $reflection->getProperty($name);
                if ($property->isPrivate() || $property->isStatic() !== in_array($name, ['castTypeCache', 'primitiveCastTypes'], true)
                    || (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function protocols(): array
    {
        return [
            'getCasts' => <<<'SOURCE'
public function getCasts()
{
    if ($this->getIncrementing()) {
        return array_merge([$this->getKeyName() => $this->getKeyType()], $this->casts);
    }
    return $this->casts;
}
SOURCE,
            'getIncrementing' => 'public function getIncrementing() { return $this->incrementing; }',
            'getKeyName' => 'public function getKeyName() { return $this->primaryKey; }',
            'getKeyType' => 'public function getKeyType() { return $this->keyType; }',
            'getCastType' => <<<'SOURCE'
protected function getCastType($key)
{
    $castType = $this->getCasts()[$key];
    if (isset(static::$castTypeCache[$castType])) {
        return static::$castTypeCache[$castType];
    }
    if ($this->isCustomDateTimeCast($castType)) {
        $convertedCastType = 'custom_datetime';
    } elseif ($this->isImmutableCustomDateTimeCast($castType)) {
        $convertedCastType = 'immutable_custom_datetime';
    } elseif ($this->isDecimalCast($castType)) {
        $convertedCastType = 'decimal';
    } elseif (class_exists($castType)) {
        $convertedCastType = $castType;
    } else {
        $convertedCastType = trim(strtolower($castType));
    }
    return static::$castTypeCache[$castType] = $convertedCastType;
}
SOURCE,
        ];
    }
}
