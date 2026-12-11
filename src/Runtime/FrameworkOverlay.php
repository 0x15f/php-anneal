<?php

declare(strict_types=1);

namespace Anneal\Runtime;

use Anneal\Support\Filesystem;
use RuntimeException;

/** Owned framework class maps; original vendor files are never changed. */
final class FrameworkOverlay
{
    public static function install(array $map, string $directory): void
    {
        $active = [];
        foreach ($map as $class => $entry) {
            if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
                if ($entry['allow_loaded'] ?? false) {
                    continue;
                }
                throw new RuntimeException('Framework overlays must activate before their target classes are loaded.');
            }
            $original = self::source($entry['original']);
            $generated = Filesystem::within($directory, $entry['file']);
            DefinitionPlan::framework($original, $generated);
            $active[$class] = $entry;
        }
        spl_autoload_register(static function (string $class) use ($active, $directory): void {
            if (isset($active[$class])) {
                require $directory.'/'.$active[$class]['file'];
            }
        }, true, true);
    }

    /** Called inside a generated pure-declaration file, immediately before its conditional class. */
    public static function prepare(string $class, array $original, array $traits, array $expected, array $interfaces = []): bool
    {
        foreach ($traits as $trait) {
            if (! trait_exists($trait) || ! DefinitionPlan::accepts($trait, $expected)) {
                $source = self::source($original);
                DefinitionPlan::framework($source, $source);
                require_once $source;

                return false;
            }
        }
        // PHP binds direct traits in source order before direct interfaces for parentless classes.
        foreach ($interfaces as $interface) {
            if (! interface_exists($interface) || ! DefinitionPlan::accepts($interface, $expected)) {
                $source = self::source($original);
                DefinitionPlan::framework($source, $source);
                require_once $source;

                return false;
            }
        }
        if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
            throw new RuntimeException('Framework target was declared during dependency loading.');
        }

        return true;
    }

    private static function source(array $source): string
    {
        return isset($source['project']) ? constant('Anneal\\Generated\\PROJECT_ROOT').'/'.$source['project'] : $source['external'];
    }
}
