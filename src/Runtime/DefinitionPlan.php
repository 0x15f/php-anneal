<?php

declare(strict_types=1);

namespace Elide\Runtime;

use Elide\Support\Filesystem;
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

    private static array $compilerTraits = [];

    private static array $framework = [];

    public static function framework(string $original, string $loaded): void
    {
        self::$framework[$original] = $loaded;
    }

    /** Resolve only an artifact-owned framework mapping registered by the loader. */
    public static function frameworkFile(string $original): string
    {
        return self::$framework[$original] ?? $original;
    }

    /** Load only pure, artifact-owned traits before any consuming application class. */
    public static function compilerTraits(array $map, string $directory): void
    {
        foreach ($map as $name => $relative) {
            $file = realpath(Filesystem::within($directory, $relative));
            if ($file === false || class_exists($name, false) || interface_exists($name, false)) {
                throw new \RuntimeException('Generated macro trait ownership mismatch.');
            }
            if (! trait_exists($name, false)) {
                require_once $file;
            }
            if (! trait_exists($name, false)) {
                throw new \RuntimeException('Generated macro trait is missing.');
            }
            $trait = new ReflectionClass($name);
            if ($trait->getName() !== $name || $trait->getFileName() !== $file) {
                throw new \RuntimeException('Generated macro trait ownership mismatch.');
            }
            self::$compilerTraits[$name] = $file;
        }
    }

    private static function ownsTrait(ReflectionClass $trait): bool
    {
        return isset(self::$compilerTraits[$trait->getName()])
            && self::$compilerTraits[$trait->getName()] === $trait->getFileName();
    }

    /** Preloaded original files stay native; cold files may use source overlays. */
    public static function sources(array $map, string $directory, string $root, array $native = []): void
    {
        self::$root = $root;
        self::$originals = $map;
        foreach ($map as $generated => $original) {
            self::$sources[$original] = isset($native[$generated]) ? $root.'/'.$original : $directory.'/'.$generated;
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
        if ($entry['internal'] ?? false) {
            $parent = $class->getParentClass();
            $interfaces = $class->getInterfaceNames();
            sort($interfaces);

            return $class->isInternal() && $class->isInterface() === $entry['interface']
                && $class->isTrait() === $entry['trait'] && $class->isEnum() === $entry['enum']
                && $class->isInstantiable() === $entry['instantiable']
                && ($parent === false ? null : $parent->getName()) === $entry['parent']
                && $interfaces === $entry['interfaces'];
        }
        $file = isset($entry['project'])
            ? (self::$sources[$entry['project']] ?? self::$root.'/'.$entry['project']) : $entry['external'];
        $file = self::$framework[$file] ?? $file;
        $parent = $class->getParentClass();
        $traits = array_keys(array_filter($class->getTraits(), static fn (ReflectionClass $trait): bool => ! self::ownsTrait($trait)));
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
            if (! self::ownsTrait($trait) && ! self::matches($trait, $expected)) {
                return false;
            }
        }

        return true;
    }
}
