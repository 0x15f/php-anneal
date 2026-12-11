<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Illuminate\Contracts\Container\BindingResolutionException;
use ReflectionClass;
use ReflectionException;

/** Cache definition identity, never services, parameter metadata or request state. */
final class DefinitionPlan
{
    private static array $accepted = [];

    private static array $sources = [];

    private static array $originals = [];

    private static ?string $root = null;

    public static function sources(array $map, string $directory, string $root): void
    {
        self::$root = $root;
        self::$originals = $map;
        foreach ($map as $generated => $original) {
            self::$sources[$original] = $directory.'/'.$generated;
        }
    }

    /** Never autoload dependencies early: unresolved or substituted definitions use original source. */
    public static function load(string $source, array $dependencies, string $directory): void
    {
        $original = self::$originals[$source];
        foreach ($dependencies as $class => $_) {
            if ((! class_exists($class, false) && ! interface_exists($class, false) && ! trait_exists($class, false))
                || ! self::accepts($class, $dependencies)) {
                self::$sources[$original] = self::$root.'/'.$original;
                require_once self::$root.'/'.$original;

                return;
            }
        }
        require_once $directory.'/'.$source;
    }

    public static function accepts(string $class, array $expected): bool
    {
        if (array_key_exists($class, self::$accepted)) {
            return self::$accepted[$class];
        }
        try {
            $reflection = new ReflectionClass($class);
        } catch (ReflectionException $error) {
            throw new BindingResolutionException("Target class [$class] does not exist.", 0, $error);
        }
        if ($reflection->getName() !== $class) {
            return self::$accepted[$class] = false;
        }

        return self::$accepted[$class] = self::matches($reflection, $expected);
    }

    private static function matches(ReflectionClass $class, array $expected): bool
    {
        $entry = $expected[$class->getName()] ?? null;
        if ($entry === null) {
            return false;
        }
        $file = isset($entry['project'])
            ? (self::$sources[$entry['project']] ?? self::$root.'/'.$entry['project']) : $entry['external'];
        $parent = $class->getParentClass();
        $traits = $class->getTraitNames();
        sort($traits);
        $interfaces = $class->getInterfaceNames();
        sort($interfaces);
        if ($class->getFileName() !== $file || $class->isInstantiable() !== $entry['instantiable'] || ($parent === false ? null : $parent->getName()) !== $entry['parent'] || $traits !== $entry['traits'] || $interfaces !== $entry['interfaces']) {
            return false;
        }
        if ($parent !== false && ! $parent->isInternal() && ! self::matches($parent, $expected)) {
            return false;
        }
        foreach ($class->getInterfaces() as $interface) {
            if (! $interface->isInternal() && ! self::matches($interface, $expected)) {
                return false;
            }
        }
        foreach ($class->getTraits() as $trait) {
            if (! self::matches($trait, $expected)) {
                return false;
            }
        }

        return true;
    }
}
